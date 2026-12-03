"""
QLoRA fine-tune of the chat model on your own replies, sized for an 8 GB GPU, exported as
a separate Ollama model next to the one you already run.

  php bin/chatmind export-training --user=ID       # storage/exports/training-uID.jsonl
  python tools/finetune/train_qlora.py storage/exports/training-uID.jsonl --name r16
  ollama create chatmind-me-r16 -q q4_K_M -f storage/finetune/runs/r16/Modelfile
  php bin/chatmind eval v4-rerank --model=chatmind-me-r16 --n=120 --seed=7 --tracks=open --user=ID

The export only holds replies from before the lab's dev cutoff, so the eval tests the
adapter on replies it never saw.

How a 9B model trains in 8 GB: the decoder is loaded in 4-bit (NF4), the output head is
quantized too, the token embedding (1B parameters for a 248k vocabulary) stays in system
RAM where a lookup is cheap, the vision tower is dropped, and the loss is computed only on
the reply tokens, so the 248k-wide logits are never built for the context. Gradient
checkpointing keeps activations small.

Runs are versioned and reversible: each lives in --dir/runs/<name>/ with its settings,
metrics, checkpoints and adapter, and nothing touches the base model. Ollama no longer
loads LoRA adapters, so the export merges the best adapter into a full copy of the base
(19 GB, safe to delete after `ollama create`, which quantizes it to Q4_K_M like the stock
model). Switching back is choosing another model; deleting a run removes it entirely. An
interrupted run continues from its last checkpoint when started again with the same name.
While training, --dir/.training is touched every step so ChatMind's background jobs stand
down (replies still work: Ollama fits the chat model in whatever GPU memory is left).

--dir (or CHATMIND_TRAIN_DIR) holds everything: the base model, Hugging Face caches,
runs. It needs about 40 GB free the first time (base weights plus a text-only copy).

  pip install torch --index-url https://download.pytorch.org/whl/cu128
  pip install "transformers>=5" peft bitsandbytes accelerate safetensors flash-linear-attention

Everything stays local and out of Git.
"""
import argparse
import glob
import json
import math
import os
import random
import shutil
import sys
import time

NEED_GB = 40
TARGETS = {
    "attn": ["q_proj", "k_proj", "v_proj", "o_proj"],
    "linear": ["in_proj_qkv", "in_proj_z", "out_proj"],  # Qwen3.5's linear-attention layers
    "mlp": ["gate_proj", "up_proj", "down_proj"],
}


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("data", nargs="?", help="JSONL from `chatmind export-training`")
    ap.add_argument("--dir", default=os.environ.get("CHATMIND_TRAIN_DIR", "storage/finetune"), help="where models, caches and runs go")
    ap.add_argument("--base", default="Qwen/Qwen3.5-9B", help="Hugging Face id or local folder (the weights behind Ollama's qwen3.5:9b)")
    ap.add_argument("--name", help="run name (default: from the settings)")
    ap.add_argument("--rank", type=int, default=16)
    ap.add_argument("--alpha", type=int, help="LoRA alpha (default: rank)")
    ap.add_argument("--dropout", type=float, default=0.0)
    ap.add_argument("--targets", default="attn,linear,mlp", help="comma list of: " + ", ".join(TARGETS))
    ap.add_argument("--lr", type=float, default=1e-4)
    ap.add_argument("--epochs", type=float, default=2.0)
    ap.add_argument("--max-steps", type=int, default=0, help="stop after this many optimizer steps (probes)")
    ap.add_argument("--max-len", type=int, default=1024, help="tokens per example; context is cut from the left")
    ap.add_argument("--batch", type=int, default=4)
    ap.add_argument("--accum", type=int, default=4)
    ap.add_argument("--holdout", type=float, default=0.05, help="share kept for validation loss")
    ap.add_argument("--eval-every", type=int, default=50, help="optimizer steps between validation and checkpoint")
    ap.add_argument("--patience", type=int, default=3, help="stop when validation loss has not improved this many evals")
    ap.add_argument("--seed", type=int, default=7)
    ap.add_argument("--export", metavar="RUN", help="only export an existing run's best adapter")
    args = ap.parse_args()

    args.dir = os.path.abspath(args.dir)
    os.makedirs(args.dir, exist_ok=True)
    for var, sub in (("HF_HOME", "hf"), ("TRITON_CACHE_DIR", "triton"), ("TORCHINDUCTOR_CACHE_DIR", "inductor")):
        os.environ.setdefault(var, os.path.join(args.dir, sub))
    os.environ.setdefault("HF_HUB_DISABLE_TELEMETRY", "1")
    os.environ.setdefault("PYTORCH_CUDA_ALLOC_CONF", "expandable_segments:True")
    args.alpha = args.alpha or args.rank

    if args.export:
        return export(args, os.path.join(args.dir, "runs", args.export))
    if not args.data:
        ap.error("the training JSONL is required")
    if shutil.disk_usage(args.dir).free / 1e9 < NEED_GB and not glob.glob(os.path.join(args.dir, "models", "*-text")):
        print(f"need about {NEED_GB} GB free in {args.dir}; use --dir on another drive", file=sys.stderr)
        return 1
    name = args.name or f"r{args.rank}a{args.alpha}-lr{args.lr:g}-e{args.epochs:g}-{args.targets.replace(',', '+')}"
    run = os.path.join(args.dir, "runs", name)
    os.makedirs(run, exist_ok=True)
    settings = {k: v for k, v in vars(args).items() if k not in ("export",)}
    saved = os.path.join(run, "settings.json")
    if os.path.exists(saved):
        old = json.load(open(saved, encoding="utf-8"))
        changed = [k for k in ("base", "rank", "alpha", "targets", "lr", "max_len", "batch", "accum", "seed", "data") if old.get(k) != settings.get(k)]
        if changed:
            print(f"run {name} exists with other settings ({', '.join(changed)}); pick another --name", file=sys.stderr)
            return 1
    json.dump(settings, open(saved, "w", encoding="utf-8"), indent=2)

    lock = os.path.join(args.dir, ".training")
    open(lock, "w").close()
    try:
        train(args, run)
    finally:
        try:
            os.remove(lock)
        except OSError:
            pass
    return export(args, run)


def text_only(base: str, root: str) -> str:
    """Qwen3.5 checkpoints are vision-language models. Training only needs the language
    model, so its tensors are copied once into a text-only checkpoint (vision tower and the
    multi-token-prediction head left out), one shard at a time to keep RAM use low."""
    from huggingface_hub import snapshot_download
    from safetensors import safe_open
    from safetensors.torch import save_file

    src = base_dir(base, root)
    if not os.path.isdir(src) or not glob.glob(os.path.join(src, "*.safetensors")):
        snapshot_download(base, local_dir=src)
    cfg = json.load(open(os.path.join(src, "config.json"), encoding="utf-8"))
    if "text_config" not in cfg:
        return src
    dst = src.rstrip("/\\") + "-text"
    if os.path.exists(os.path.join(dst, "config.json")):
        return dst
    os.makedirs(dst, exist_ok=True)
    text = dict(cfg["text_config"])
    text["architectures"] = [cfg["architectures"][0].replace("ForConditionalGeneration", "ForCausalLM")]
    text["tie_word_embeddings"] = cfg.get("tie_word_embeddings", False)
    text.setdefault("torch_dtype", cfg.get("torch_dtype", "bfloat16"))
    index = json.load(open(os.path.join(src, "model.safetensors.index.json"), encoding="utf-8"))["weight_map"]
    weight_map = {}
    for shard in sorted(set(index.values())):
        out = {}
        with safe_open(os.path.join(src, shard), "pt") as f:
            for key in f.keys():
                if key.startswith("model.language_model."):
                    out["model." + key[len("model.language_model."):]] = f.get_tensor(key)
                elif key == "lm_head.weight":
                    out[key] = f.get_tensor(key)
        if out:
            save_file(out, os.path.join(dst, shard), metadata={"format": "pt"})
            weight_map.update({k: shard for k in out})
        print(f"  text-only copy: {shard} ({len(out)} tensors)", flush=True)
    json.dump({"metadata": {}, "weight_map": weight_map}, open(os.path.join(dst, "model.safetensors.index.json"), "w"), indent=1)
    json.dump(text, open(os.path.join(dst, "config.json"), "w"), indent=2)
    for f in os.listdir(src):
        if f.startswith(("tokenizer", "vocab", "merges", "chat_template", "generation_config")):
            shutil.copy(os.path.join(src, f), dst)
    return dst


def load(args, path: str):
    import torch
    from transformers import AutoModelForCausalLM, BitsAndBytesConfig

    quant = BitsAndBytesConfig(
        load_in_4bit=True, bnb_4bit_quant_type="nf4", bnb_4bit_use_double_quant=True,
        bnb_4bit_compute_dtype=torch.bfloat16,
        # Quantize the output head as well (by default it stays in bf16: 2 GB for this
        # vocabulary); keep the tiny, precision-sensitive gate projections in bf16.
        llm_int8_skip_modules=["in_proj_a", "in_proj_b"],
        llm_int8_enable_fp32_cpu_offload=True,
    )
    model = AutoModelForCausalLM.from_pretrained(
        path, quantization_config=quant, dtype=torch.bfloat16,
        device_map={"model.embed_tokens": "cpu", "model.layers": 0, "model.norm": 0, "model.rotary_emb": 0, "lm_head": 0},
    )
    model.config.use_cache = False
    model.gradient_checkpointing_enable(gradient_checkpointing_kwargs={"use_reentrant": False})
    return model


def encode(tok, rows, max_len: int):
    """Prompt and reply tokens. The prompt is rendered exactly as at inference with thinking
    off (Ollama's renderer adds the same empty think block), and only the reply (plus the
    end-of-turn token) is learned: the model should sound like you, not like your friends."""
    out = []
    end = tok.convert_tokens_to_ids("<|im_end|>")
    for r in rows:
        msgs = r["messages"]
        prompt = tok.apply_chat_template(msgs[:-1], tokenize=False, add_generation_prompt=True, enable_thinking=False)
        p = tok(prompt, add_special_tokens=False)["input_ids"]
        a = tok(msgs[-1]["content"], add_special_tokens=False)["input_ids"] + [end]
        if len(a) >= max_len // 2:
            continue
        keep = max_len - len(a)
        if len(p) > keep:
            # The Qwen3.5 template refuses a system turn alone; this is exactly what it renders for one.
            head = tok(f"<|im_start|>system\n{msgs[0]['content']}<|im_end|>\n", add_special_tokens=False)["input_ids"]
            p = head + p[len(p) - (keep - len(head)):]  # keep the system turn, cut the oldest context
        out.append((p, a))
    return out


def batches(items, batch: int, seed: int):
    """Batches of similar length (less padding), in a fresh random order every epoch."""
    rng = random.Random(seed)
    order = sorted(range(len(items)), key=lambda i: len(items[i][0]) + len(items[i][1]) + rng.random())
    groups = [order[i:i + batch] for i in range(0, len(order), batch)]
    rng.shuffle(groups)
    return groups


def collate(items, ids, pad: int, device):
    import torch

    seqs = [items[i][0] + items[i][1] for i in ids]
    width = max(map(len, seqs))
    x = torch.full((len(seqs), width), pad, dtype=torch.long)
    mask = torch.zeros((len(seqs), width), dtype=torch.long)
    labels = torch.full((len(seqs), width), -100, dtype=torch.long)
    for j, i in enumerate(ids):
        p, a = items[i]
        n = len(p) + len(a)
        x[j, :n] = torch.tensor(p + a)
        mask[j, :n] = 1
        labels[j, len(p):n] = torch.tensor(a)
    return x.to(device), mask.to(device), labels.to(device)


def loss_on_replies(model, x, mask, labels):
    """Next-token loss on reply tokens only, without building logits for the whole sequence."""
    import torch

    inner = model.get_base_model()
    hidden = inner.model(input_ids=x, attention_mask=mask).last_hidden_state
    target = labels[:, 1:]
    keep = target != -100
    h = hidden[:, :-1][keep]
    logits = inner.lm_head(h).float()
    return torch.nn.functional.cross_entropy(logits, target[keep], reduction="sum"), int(keep.sum())


def train(args, run: str) -> None:
    import torch
    from peft import LoraConfig, PeftModel, get_peft_model
    from transformers import AutoTokenizer

    torch.manual_seed(args.seed)
    rows = [json.loads(l) for l in open(args.data, encoding="utf-8") if l.strip()]
    if len(rows) < 200:
        raise SystemExit(f"only {len(rows)} examples: too few for a useful adapter")
    random.Random(args.seed).shuffle(rows)
    k = max(50, int(len(rows) * args.holdout))
    val_rows, train_rows = rows[:k], rows[k:]

    path = text_only(args.base, args.dir)
    tok = AutoTokenizer.from_pretrained(path)
    train_set, val_set = encode(tok, train_rows, args.max_len), encode(tok, val_rows, args.max_len)
    tokens = sum(len(p) + len(a) for p, a in train_set)
    print(f"{len(train_set)} train / {len(val_set)} validation examples, {tokens} training tokens per epoch", flush=True)

    model = load(args, path)
    ckpts = sorted(glob.glob(os.path.join(run, "checkpoints", "step-*")), key=lambda p: int(p.rsplit("-", 1)[1]))
    targets = sorted({m for t in args.targets.split(",") for m in TARGETS[t.strip()]})
    if ckpts:
        model = PeftModel.from_pretrained(model, ckpts[-1], is_trainable=True)
    else:
        model = get_peft_model(model, LoraConfig(r=args.rank, lora_alpha=args.alpha, lora_dropout=args.dropout,
                                                 target_modules=targets, bias="none", task_type="CAUSAL_LM"))
    trainable = sum(p.numel() for p in model.parameters() if p.requires_grad)
    print(f"LoRA r={args.rank} alpha={args.alpha} on {targets}: {trainable / 1e6:.1f}M trainable parameters", flush=True)

    import bitsandbytes as bnb
    params = [p for p in model.parameters() if p.requires_grad]
    opt = bnb.optim.AdamW8bit(params, lr=args.lr, weight_decay=0.0, betas=(0.9, 0.999))
    per_epoch = math.ceil(len(train_set) / args.batch / args.accum)
    total = args.max_steps or max(1, int(per_epoch * args.epochs))
    warm = max(1, int(0.05 * total))
    sched = torch.optim.lr_scheduler.LambdaLR(opt, lambda s: min(1.0, (s + 1) / warm) * (0.1 + 0.9 * 0.5 * (1 + math.cos(math.pi * min(1.0, s / total)))))

    state = {"step": 0, "best": None, "best_step": None, "bad": 0, "log": []}
    if ckpts:
        state = json.load(open(os.path.join(ckpts[-1], "trainer.json"), encoding="utf-8"))
        opt.load_state_dict(torch.load(os.path.join(ckpts[-1], "optimizer.pt"), weights_only=False))
        sched.load_state_dict(torch.load(os.path.join(ckpts[-1], "scheduler.pt"), weights_only=False))
        print(f"resuming {os.path.basename(run)} from step {state['step']}", flush=True)

    lock = os.path.join(args.dir, ".training")
    device = torch.device("cuda")
    pad = tok.pad_token_id if tok.pad_token_id is not None else tok.convert_tokens_to_ids("<|endoftext|>")
    model.train()
    started, done_tokens = time.time(), 0
    epoch = state["step"] // per_epoch
    skip = (state["step"] % per_epoch) * args.accum
    while state["step"] < total:
        groups = batches(train_set, args.batch, args.seed + epoch)[skip:]
        skip = 0
        for g in range(0, len(groups), args.accum):
            chunk = groups[g:g + args.accum]
            if len(chunk) < args.accum and args.epochs >= 1:
                break
            n_tok = sum(int((collate(train_set, ids, pad, "cpu")[2] != -100).sum()) for ids in chunk)
            run_loss = 0.0
            for ids in chunk:
                x, m, y = collate(train_set, ids, pad, device)
                loss, _ = loss_on_replies(model, x, m, y)
                (loss / max(1, n_tok)).backward()
                run_loss += loss.item()
                done_tokens += int(m.sum())
            torch.nn.utils.clip_grad_norm_(params, 1.0)
            opt.step()
            sched.step()
            opt.zero_grad(set_to_none=True)
            state["step"] += 1
            os.utime(lock) if os.path.exists(lock) else open(lock, "w").close()
            if state["step"] % 10 == 0 or state["step"] == 1:
                rate = done_tokens / max(1e-9, time.time() - started)
                print(f"step {state['step']}/{total} loss {run_loss / max(1, n_tok):.4f} lr {sched.get_last_lr()[0]:.2e} "
                      f"{rate:.0f} tok/s, peak {torch.cuda.max_memory_allocated() / 1e9:.2f} GB", flush=True)
            if state["step"] % args.eval_every == 0 or state["step"] >= total:
                v = evaluate(model, val_set, args.batch, pad, device)
                state["log"].append({"step": state["step"], "train": run_loss / max(1, n_tok), "val": v, "at": time.strftime("%Y-%m-%d %H:%M:%S")})
                improved = state["best"] is None or v < state["best"] - 1e-4
                if improved:
                    state.update(best=v, best_step=state["step"], bad=0)
                    model.save_pretrained(os.path.join(run, "best"))
                else:
                    state["bad"] += 1
                print(f"validation loss {v:.4f} (best {state['best']:.4f} at step {state['best_step']})", flush=True)
                checkpoint(model, opt, sched, state, run)
                if state["bad"] >= args.patience:
                    print("validation loss stopped improving: stopping early (the best adapter is kept)", flush=True)
                    total = state["step"]
                model.train()
            if state["step"] >= total:
                break
        epoch += 1
    json.dump({"best_val": state["best"], "best_step": state["best_step"], "steps": state["step"], "log": state["log"],
               "train_examples": len(train_set), "val_examples": len(val_set)},
              open(os.path.join(run, "metrics.json"), "w", encoding="utf-8"), indent=2)


def evaluate(model, items, batch: int, pad: int, device) -> float:
    import torch

    model.eval()
    total, count = 0.0, 0
    with torch.no_grad():
        for ids in batches(items, batch, 0):
            x, m, y = collate(items, ids, pad, device)
            loss, n = loss_on_replies(model, x, m, y)
            total, count = total + loss.item(), count + n
    return total / max(1, count)


def checkpoint(model, opt, sched, state, run: str) -> None:
    """Adapter, optimizer and position, written to a temp folder then renamed, so a crash
    mid-save never leaves a broken checkpoint. The last two are kept."""
    import torch

    root = os.path.join(run, "checkpoints")
    tmp = os.path.join(root, f".tmp-{state['step']}")
    shutil.rmtree(tmp, ignore_errors=True)
    model.save_pretrained(tmp)
    torch.save(opt.state_dict(), os.path.join(tmp, "optimizer.pt"))
    torch.save(sched.state_dict(), os.path.join(tmp, "scheduler.pt"))
    json.dump(state, open(os.path.join(tmp, "trainer.json"), "w", encoding="utf-8"))
    final = os.path.join(root, f"step-{state['step']}")
    shutil.rmtree(final, ignore_errors=True)
    os.replace(tmp, final)
    for old in sorted(glob.glob(os.path.join(root, "step-*")), key=lambda p: int(p.rsplit("-", 1)[1]))[:-2]:
        shutil.rmtree(old, ignore_errors=True)


def export(args, run: str) -> int:
    """Best adapter merged into a full copy of the base checkpoint (vision included), plus a
    Modelfile for it. Ollama no longer loads LoRA adapters, so it imports the merged weights
    and quantizes them itself; the merged copy can be deleted once the model is created."""
    best = os.path.join(run, "best")
    if not os.path.isdir(best):
        print(f"no trained adapter in {run}", file=sys.stderr)
        return 1
    merged = merge(best, base_dir(args.base, args.dir), os.path.join(run, "merged"))
    with open(os.path.join(run, "Modelfile"), "w", encoding="utf-8") as fh:
        fh.write(f"FROM {merged}\n")
    name = os.path.basename(run.rstrip("/\\"))
    print(f"done. Next: ollama create chatmind-me-{name} -q q4_K_M -f {os.path.join(run, 'Modelfile')}")
    return 0


def base_dir(base: str, root: str) -> str:
    return base if os.path.isdir(base) else os.path.join(root, "models", base.split("/")[-1])


def merge(adapter: str, src: str, dst: str) -> str:
    """W += (alpha / r) * B @ A for every adapted weight, one shard at a time (low RAM).
    Adapter keys name the text-only model; the original checkpoint nests the language
    model under model.language_model, so the names are mapped back."""
    import torch
    from safetensors import safe_open
    from safetensors.torch import save_file

    cfg = json.load(open(os.path.join(adapter, "adapter_config.json"), encoding="utf-8"))
    scale = cfg["lora_alpha"] / (cfg["r"] ** 0.5 if cfg.get("use_rslora") else cfg["r"])
    lora = {}
    with safe_open(os.path.join(adapter, "adapter_model.safetensors"), "pt") as f:
        for key in f.keys():
            name, part = key.removeprefix("base_model.model.").rsplit(".lora_", 1)
            lora.setdefault(name.replace("model.", "model.language_model.", 1) + ".weight", {})[part[0]] = f.get_tensor(key)
    if os.path.exists(os.path.join(dst, ".complete")):
        return dst
    os.makedirs(dst, exist_ok=True)
    done = 0
    index = json.load(open(os.path.join(src, "model.safetensors.index.json"), encoding="utf-8"))["weight_map"]
    for shard in sorted(set(index.values())):
        out = {}
        with safe_open(os.path.join(src, shard), "pt") as f:
            for key in f.keys():
                w = f.get_tensor(key)
                if key in lora:
                    ab = lora[key]
                    w = (w.float() + scale * (ab["B"].float() @ ab["A"].float())).to(w.dtype)
                    done += 1
                out[key] = w
        save_file(out, os.path.join(dst, shard), metadata={"format": "pt"})
        print(f"  merged {shard}", flush=True)
    if done != len(lora):
        raise RuntimeError(f"merged {done} of {len(lora)} adapted weights: names did not match the base")
    for f in os.listdir(src):
        if f.endswith((".json", ".jinja", ".txt")) and not os.path.isdir(os.path.join(src, f)):
            shutil.copy(os.path.join(src, f), dst)
    open(os.path.join(dst, ".complete"), "w").close()
    return dst


if __name__ == "__main__":
    sys.exit(main())
