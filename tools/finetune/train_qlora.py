"""
QLoRA fine-tune of a chat model on your own replies, then export to GGUF for Ollama.

  php bin/chatmind export-training --user=ID          # storage/exports/training-uID.jsonl
  python tools/finetune/train_qlora.py storage/exports/training-uID.jsonl --base unsloth/Qwen3-8B-unsloth-bnb-4bit
  ollama create chatmind-me -f storage/finetune/Modelfile
  php bin/chatmind eval v4-rerank --model=chatmind-me --n=120 --seed=7 --tracks=open --cands=6 --user=ID

The export only holds replies from before the lab's dev cutoff, so the eval above tests
the adapter on replies it never saw. Needs an NVIDIA GPU (8 GB is enough for an 8B model
in 4-bit with these settings), about 15 GB of free disk, and:

  pip install unsloth   (pulls torch, transformers, peft, trl, bitsandbytes)

Everything stays local: the data, the adapter and the GGUF land in storage/finetune/
(git-ignored).
"""
import argparse
import json
import os
import random
import sys


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("data", help="JSONL from `chatmind export-training`")
    ap.add_argument("--base", default="unsloth/Qwen3-8B-unsloth-bnb-4bit", help="4-bit base model on Hugging Face")
    ap.add_argument("--out", default="storage/finetune")
    ap.add_argument("--epochs", type=float, default=2.0)
    ap.add_argument("--rank", type=int, default=16)
    ap.add_argument("--lr", type=float, default=2e-4)
    ap.add_argument("--max-len", type=int, default=1024)
    ap.add_argument("--quant", default="q4_k_m", help="GGUF quantization for Ollama")
    ap.add_argument("--holdout", type=float, default=0.05, help="share kept for validation loss")
    args = ap.parse_args()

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
        target_modules=["q_proj", "k_proj", "v_proj", "o_proj", "gate_proj", "up_proj", "down_proj"],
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
    model.save_pretrained(adapter)
    tok.save_pretrained(adapter)
    model.save_pretrained_gguf(os.path.join(args.out, "gguf"), tok, quantization_method=args.quant)
    gguf = next(f for f in os.listdir(os.path.join(args.out, "gguf")) if f.endswith(".gguf"))
    with open(os.path.join(args.out, "Modelfile"), "w", encoding="utf-8") as fh:
        fh.write(f"FROM ./gguf/{gguf}\nPARAMETER temperature 0.8\n")
    print(f"done. Next: ollama create chatmind-me -f {os.path.join(args.out, 'Modelfile')}")
    return 0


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
