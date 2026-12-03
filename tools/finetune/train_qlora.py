"""
QLoRA fine-tune of a chat model on your own replies, then export to GGUF for Ollama.

  php bin/chatmind export-training --user=ID          # storage/exports/training-uID.jsonl
  python tools/finetune/train_qlora.py storage/exports/training-uID.jsonl --dir E:/chatmind-train \
         --base unsloth/Qwen3-8B-unsloth-bnb-4bit --ollama-base qwen3:8b --llama-cpp E:/llama.cpp
  ollama create chatmind-me -f E:/chatmind-train/Modelfile
  php bin/chatmind eval v4-rerank --model=chatmind-me --n=120 --seed=7 --tracks=open --cands=6 --user=ID

The export only holds replies from before the lab's dev cutoff, so the eval above tests
the adapter on replies it never saw.

--dir (or CHATMIND_TRAIN_DIR) holds everything this downloads or writes: the Hugging Face
cache with the 4-bit base, checkpoints and the adapter. Point it at a drive with room;
the script checks free space before downloading. The result is a small LoRA adapter
(GGUF, ~100 MB) that Ollama applies on top of the base model you already have
(Modelfile: FROM <ollama-base> + ADAPTER), so no merged copy of the model is written.
The adapter must be trained on the same weights as --ollama-base (e.g. Qwen3-8B for
qwen3:8b). Needs an NVIDIA GPU (8 GB is enough for an 8B model in 4-bit with these
settings), about 12 GB free in --dir, and:

  pip install unsloth gguf   (pulls torch, transformers, peft, trl, bitsandbytes)
  git clone --depth 1 https://github.com/ggml-org/llama.cpp   (for convert_lora_to_gguf.py)

Everything stays local and out of Git.
"""
import argparse
import json
import os
import random
import shutil
import subprocess
import sys

NEED_GB = 12  # 4-bit base (~6) + torch kernels cache + checkpoints + adapter, with margin


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("data", help="JSONL from `chatmind export-training`")
    ap.add_argument("--base", default="unsloth/Qwen3-8B-unsloth-bnb-4bit", help="4-bit base model on Hugging Face")
    ap.add_argument("--dir", default=os.environ.get("CHATMIND_TRAIN_DIR", "storage/finetune"), help="where caches, checkpoints and outputs go")
    ap.add_argument("--ollama-base", default="qwen3:8b", help="Ollama model the adapter is applied to (same weights as --base)")
    ap.add_argument("--llama-cpp", default=os.environ.get("LLAMA_CPP_DIR"), help="llama.cpp checkout, for convert_lora_to_gguf.py")
    ap.add_argument("--epochs", type=float, default=2.0)
    ap.add_argument("--rank", type=int, default=16)
    ap.add_argument("--lr", type=float, default=2e-4)
    ap.add_argument("--max-len", type=int, default=1024)
    ap.add_argument("--holdout", type=float, default=0.05, help="share kept for validation loss")
    args = ap.parse_args()
    args.out = os.path.abspath(args.dir)
    os.makedirs(args.out, exist_ok=True)
    free = shutil.disk_usage(args.out).free / 1e9
    if free < NEED_GB:
        print(f"only {free:.1f} GB free where --dir points ({args.out}); need about {NEED_GB} GB. "
              "Use --dir on another drive.", file=sys.stderr)
        return 1
    # Every download and cache goes under --dir, not the system drive.
    for var, sub in (("HF_HOME", "hf"), ("HF_DATASETS_CACHE", "hf/datasets"), ("TRITON_CACHE_DIR", "triton"),
                     ("TORCHINDUCTOR_CACHE_DIR", "inductor"), ("UNSLOTH_CACHE_DIR", "unsloth")):
        os.environ[var] = os.path.join(args.out, sub)

    rows = [json.loads(l) for l in open(args.data, encoding="utf-8") if l.strip()]
    if len(rows) < 200:
        print(f"only {len(rows)} examples: too few for a useful adapter", file=sys.stderr)
        return 1
    random.Random(7).shuffle(rows)
    k = max(20, int(len(rows) * args.holdout))
    val, train = rows[:k], rows[k:]
    print(f"{len(train)} train / {len(val)} validation examples")

    from unsloth import FastLanguageModel  # imported late: heavy, and only needed here
    from unsloth.chat_templates import train_on_responses_only
    from datasets import Dataset
    from trl import SFTConfig, SFTTrainer

    model, tok = FastLanguageModel.from_pretrained(args.base, max_seq_length=args.max_len, load_in_4bit=True)
    model = FastLanguageModel.get_peft_model(
        model, r=args.rank, lora_alpha=args.rank, lora_dropout=0.0, bias="none",
        target_modules=targets(model),
        use_gradient_checkpointing="unsloth", random_state=7,
    )

    def render(batch):
        return {"text": [tok.apply_chat_template(m, tokenize=False, add_generation_prompt=False) for m in batch["messages"]]}

    ds_train = Dataset.from_list(train).map(render, batched=True, remove_columns=["messages"])
    ds_val = Dataset.from_list(val).map(render, batched=True, remove_columns=["messages"])
    trainer = SFTTrainer(
        model=model, tokenizer=tok, train_dataset=ds_train, eval_dataset=ds_val,
        args=SFTConfig(
            output_dir=os.path.join(args.out, "checkpoints"), dataset_text_field="text", max_seq_length=args.max_len,
            per_device_train_batch_size=2, gradient_accumulation_steps=8, num_train_epochs=args.epochs,
            learning_rate=args.lr, lr_scheduler_type="cosine", warmup_ratio=0.03, weight_decay=0.01,
            logging_steps=10, eval_strategy="steps", eval_steps=100, save_strategy="no",
            optim="adamw_8bit", seed=7, report_to="none",
        ),
    )
    # Learn only the replies, not the context: the model should sound like you, not like your friends.
    trainer = train_on_responses_only(trainer, **response_markers(tok))
    trainer.train()
    print("validation:", trainer.evaluate())

    adapter = os.path.join(args.out, "adapter")
    model.save_pretrained(adapter)  # LoRA weights only (~100 MB), no merged model
    tok.save_pretrained(adapter)
    if not args.llama_cpp:
        print(f"adapter saved in {adapter}. Convert it with llama.cpp's convert_lora_to_gguf.py (pass --llama-cpp).")
        return 0
    gguf = os.path.join(args.out, "adapter.gguf")
    subprocess.run([sys.executable, os.path.join(args.llama_cpp, "convert_lora_to_gguf.py"), adapter,
                    "--outfile", gguf, "--outtype", "f16"], check=True)
    with open(os.path.join(args.out, "Modelfile"), "w", encoding="utf-8") as fh:
        fh.write(f"FROM {args.ollama_base}\nADAPTER {gguf}\nPARAMETER temperature 0.8\n")
    print(f"done. Next: ollama create chatmind-me -f {os.path.join(args.out, 'Modelfile')}")
    return 0


def targets(model) -> list:
    """The usual attention and MLP projections, keeping only the ones this architecture has
    (hybrid models such as Qwen3.5 name some layers differently)."""
    wanted = {"q_proj", "k_proj", "v_proj", "o_proj", "gate_proj", "up_proj", "down_proj"}
    have = {name.rsplit(".", 1)[-1] for name, _ in model.named_modules()}
    found = sorted(wanted & have)
    if len(found) < 4:
        raise SystemExit(f"unexpected architecture, projections found: {found}")
    return found


def response_markers(tok) -> dict:
    """Where the user turn and the assistant turn start in this model's chat template."""
    probe = tok.apply_chat_template([{"role": "user", "content": "U"}, {"role": "assistant", "content": "A"}], tokenize=False)
    if "<|im_start|>" in probe:  # Qwen, many others (ChatML)
        return {"instruction_part": "<|im_start|>user\n", "response_part": "<|im_start|>assistant\n"}
    if "<start_of_turn>" in probe:  # Gemma
        return {"instruction_part": "<start_of_turn>user\n", "response_part": "<start_of_turn>model\n"}
    if "[INST]" in probe:  # Mistral / Ministral
        return {"instruction_part": "[INST]", "response_part": "[/INST]"}
    raise SystemExit("unknown chat template; add its markers to response_markers()")


if __name__ == "__main__":
    sys.exit(main())
