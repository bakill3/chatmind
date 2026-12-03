# Evaluating reply quality

ChatMind's goal is replies you can't tell apart from your own. This page explains how that is measured, so improvements are real and not artifacts of the metric.

```
php bin/chatmind eval full                 # benchmark the current pipeline
php bin/chatmind eval naive                # a deliberately plain baseline
php bin/chatmind eval no-retrieval         # ablations: switch one stage off
php bin/chatmind eval list                 # every run so far
php bin/chatmind eval compare 3 7          # paired difference between two runs
```

Options: `--model=qwen3:8b`, `--n=120` (test cases), `--seed=7`, `--tracks=open,intent`.

Then open **Blind test** (the fingerprint icon in the sidebar) to judge runs yourself.

## The dataset

Built from your synced and imported chats, then frozen to `storage/lab/<name>.json`, so every run with the same name and seed sees the same cases.

- **Temporal split.** All messages are ordered by time. The last 15% of *your* replies form the test period; everything before the cutoff is history. A draft for a test case only sees messages sent before that reply, and the style profile and retrieval index are rebuilt from pre-cutoff data. Nothing from the future leaks in.
- **Cases** are (their message → your reply) turns, sampled across chats so one busy chat can't dominate. Each case is tagged *thin* (under 40 of your messages in that chat before the cutoff) or *rich*.
- **Intent track.** For the second track, a helper model writes a short neutral description of what your real reply does ("agrees, asks what time"). The draft gets that as its "What do you want to say?" notes. This separates *voice* from *intent*: in the open track a draft can be a perfectly valid reply that just says something different from what you said.

## The judge (authorship classifier)

A logistic regression over character 1–4-grams, word n-grams and shape features (length, line count, casing, punctuation, emoji). It's trained fresh for each dataset:

- **Positives:** your messages from *before* the cutoff.
- **Negatives:** other people's messages from before the cutoff, plus drafts from the `naive` pipeline on pre-cutoff turns, which are hard negatives with an "AI voice". The ChatMind pipeline under test is never used for training, so it can't learn to reward its own output.
- **Check on unseen data.** The run prints the judge's AUC for telling your post-cutoff messages from other people's post-cutoff messages. If that number is low, the judge is weak, and its verdicts on drafts mean little.

## Metrics

| Metric | What it means | Good |
|---|---|---|
| **Judge AUC real vs draft** | Chance the judge rates a random real reply more "you" than a random draft. | Lower. **0.5 = indistinguishable.** |
| Drafts passing as you | Share of drafts scored above the judge's median for real replies. | Higher, up to 50%. |
| Length error | Mean absolute log ratio of draft length to real length. | Lower |
| Line count matches | Draft has the same number of lines (double texts) as the real reply. | Higher |
| Echoes the message | Draft mostly repeats the message it answers. | 0% |
| Unsupported specifics | Draft mentions a time, number or place that isn't in the conversation or notes. | 0% |
| AI-tell phrases | "Let me know if", "I hope", "Absolutely!", "As an AI" and similar. | 0% |
| Human spot rate | In the blind test, how often you pick the real reply. | **50% = you're guessing** |

Every number comes with a **95% interval**: a seeded bootstrap for means and AUC, and a Wilson interval for proportions. Two runs whose intervals overlap heavily are not shown to differ. `eval compare` computes **paired** differences on the cases both runs share, which is far more sensitive than comparing two separate means.

## What is deliberately not used

- **Word overlap with the real reply** (BLEU, Jaccard). Two equally natural replies can share no words.
- **The in-app "% your style" score.** `polish()` forces your casing and emoji habits and that score then rewards exactly those, so the pipeline can beat your own messages on it. It stays as a UI hint only.
- **Accuracy from one run.** With 120 cases a 5-point difference is often noise; check the interval.

## Variants

| Variant | What it switches off |
|---|---|
| `full` | Nothing: the pipeline the Reply Studio uses |
| `naive` | A one-paragraph prompt with the last 15 messages: the floor everything must beat |
| `no-retrieval` | Similar past exchanges |
| `no-habits` | Measured writing habits (length, casing, bursts…) |
| `no-polish` | The post-processing that applies your casing, period and emoji habits |
| `no-retry` | Automatic rewrite of drafts that echo, laugh at personal messages, or copy your notes |
| `v2` | `full` plus examples borrowed from your other chats when this one is thin (masked for numbers, emails and links) |
| `v2-rerank` | `v2`, writing 3 drafts and keeping the one a separate voice model likes most |
| `v2-rerank-no-crosschat` | `v2-rerank` without borrowed examples |
| `v3`, `v3-rerank` | `v2` plus a target for how many messages and characters you usually send in answer to similar messages |

New techniques are added as variants first and kept only when `eval compare` shows a difference whose interval excludes zero.

## Results

One dataset (120 held-out replies, temporal split, seed 7), qwen3:8b, December 2026. Brackets are 95% bootstrap intervals. Lower AUC is better: 0.5 means the judge cannot tell drafts from real replies. "Passing" means the judge scored the draft at least as "you" as an average real reply.

| Variant | AUC, open | Passing, open | AUC, intent | Passing, intent | Echoes |
|---|---|---|---|---|---|
| naive | 0.943 [0.913, 0.970] | 2.5% | 0.951 | 0.0% | 0.8% |
| full | 0.808 [0.755, 0.854] | 8.3% | 0.852 | 4.2% | 10.8% |
| no-retrieval | 0.803 | 10.8% | 0.861 | 3.3% | 12.5% |
| no-habits | 0.858 | 10.0% | 0.868 | 6.7% | 6.7% |
| no-polish | 0.828 | 8.3% | 0.886 | 3.3% | 10.8% |
| no-retry | 0.812 | 8.3% | 0.855 | 4.2% | 10.8% |
| v2 | 0.759 [0.701, 0.811] | 15.0% | 0.839 | 5.8% | 8.3% |
| v2-rerank | 0.684 [0.625, 0.740] | 25.0% | 0.699 | 19.2% | 5.0% |
| v2-rerank-no-crosschat | 0.712 | 19.2% | 0.721 | 19.2% | 5.0% |
| v3 | 0.745 [0.685, 0.798] | 14.2% | 0.775 | 12.5% | 6.7% |
| **v3-rerank** | **0.635 [0.578, 0.698]** | **29.2%** | **0.651** | **25.8%** | 4.2% |

What this supports:

- Of the original stages, only habits clearly matter: switching them off moves AUC from 0.808 to 0.858.
- Retrieval within the same chat did not measurably help on its own (0.803 vs 0.808). Polish and retry are within noise on authorship. Retry stays because it cuts echoes, which the judge does not measure.
- Borrowed examples help: v2 vs full has a paired difference in P(you) of +0.038 [0.007, 0.069]. Ranking with and without borrowing points the same way, but those intervals overlap.
- The shape target mostly fixes length (log length error 1.09 to 1.00 without ranking) and helps the intent track. Line-count match did not move.
- Ranking is the largest single gain. It now runs in production: the Reply Studio streams the first draft, then writes two more and keeps the best. Shadow drafts do the same.

Limits:

- The ranker and the judge are both character-level classifiers of you vs other people. They are trained separately: the ranker never sees drafts as negatives here, uses fewer feature groups and a different seed. They can still share blind spots, so part of the ranking gain may be the ranker learning what the judge rewards. The blind spot-the-real-one test at /app/lab does not have this problem and is the check to trust.
- One dataset, one model, one person's chats. These are not general claims.
- Content is not scored for correctness. A draft can sound like you and still say something you would not.

## Base models

Same variant (`v3-rerank`, 6 candidates), same frozen dataset (a new 120-reply dev set for the current account, seed 7), same prompts, on an RTX 4060 with 8 GB of VRAM. The word-only judge is trained on word features alone with its own seed, so it cannot be fooled by the character statistics the ranker optimizes. That makes it the deciding measure here. Other-dialect slips count Brazilian forms in drafts that the user writes in under 0.3% of their own messages. Real replies score 2.5% on that measure.

| Model | Main judge AUC | Word judge AUC | Echoes | Unsupported specifics | Dialect slips | Median latency |
|---|---|---|---|---|---|---|
| qwen3:8b (baseline) | 0.598 [0.525, 0.665] | 0.615 [0.547, 0.684] | 9.2% | 0.8% | 3.3% | 2.6 s |
| **qwen3.5:9b** | 0.407 [0.340, 0.466] | **0.493 [0.427, 0.555]** | 0.0% | 2.5% | 2.5% | 2.4 s |
| gemma4:e4b | 0.364 [0.293, 0.430] | 0.561 [0.486, 0.633] | 0.0% | 1.7% | 10.0% | 1.7 s |
| ministral-3:8b | 0.539 [0.472, 0.605] | 0.703 [0.640, 0.764] | 0.0% | 5.8% | 10.0% | 4.8 s |

Paired bootstrap on the shared cases (B minus A, 95% interval):

- qwen3:8b to qwen3.5:9b: word judge −0.123 [−0.198, −0.044], main judge −0.191 [−0.259, −0.125]. Better on both.
- qwen3:8b to gemma4:e4b: main judge −0.234 [−0.297, −0.172], but word judge −0.055 [−0.128, +0.024]. Its gain is mostly in character statistics.
- qwen3.5:9b to gemma4:e4b: word judge +0.068 [−0.002, +0.135], in qwen3.5's favour, borderline.
- qwen3:8b to ministral-3:8b: word judge +0.088 [+0.025, +0.166]. Worse.

The main judge going below 0.5 for qwen3.5 and gemma4 means the ranker now over-fits what that judge rewards: it shares the character feature group. From here on, decisions use the word judge and the blind test.

gemma4:e4b sounds the most European Portuguese at a glance but uses "a gente" and "pra" in one draft in ten. ministral writes long, roleplay-like replies with the most invented details. AMÁLIA (a 9B European Portuguese model) is not in the Ollama library yet; it can be imported as a GGUF and run through this same benchmark.

## Privacy

Benchmarks stay local: the dataset file is in `storage/lab/` (git-ignored) and runs live in your database. Deleting a conversation or your account removes its cases and judgments.
