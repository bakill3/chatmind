"""Transcribe voice notes for ChatMind with faster-whisper, fully offline.

Reads a JSON list of {"id": int, "path": str} on stdin and prints one JSON object
per line: {"id", "text", "lang", "seconds"} or {"id", "error"}. The model loads once
per batch. Settings come from the environment:

  WHISPER_MODEL   model size or path (default "small")
  WHISPER_DEVICE  "cpu" (default) or "cuda". CPU leaves the GPU to the chat model, and on
                  Windows CUDA also needs the cuBLAS/cuDNN DLLs, without which it can hang.

Setup: python -m venv storage/py/venv && storage/py/venv/Scripts/pip install faster-whisper "av<16"
"""
import json
import os
import sys


def load_model():
    from faster_whisper import WhisperModel

    size = os.environ.get("WHISPER_MODEL", "small")
    if os.environ.get("WHISPER_DEVICE", "cpu") == "cuda":
        return WhisperModel(size, device="cuda", compute_type="int8_float16")
    return WhisperModel(size, device="cpu", compute_type="int8")


def main():
    items = json.load(sys.stdin)
    if not items:
        return
    model = load_model()
    for item in items:
        try:
            segments, info = model.transcribe(item["path"], beam_size=1, vad_filter=True)
            text = " ".join(s.text.strip() for s in segments).strip()
            out = {"id": item["id"], "text": text, "lang": info.language, "seconds": round(info.duration, 1)}
        except Exception as e:  # one bad file must not stop the batch
            out = {"id": item["id"], "error": str(e)[:300]}
        print(json.dumps(out, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stdin.reconfigure(encoding="utf-8")
    main()
