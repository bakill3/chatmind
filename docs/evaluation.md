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

New techniques are added as variants first and kept only when `eval compare` shows a difference whose interval excludes zero.

## Privacy

Benchmarks stay local: the dataset file is in `storage/lab/` (git-ignored) and runs live in your database. Deleting a conversation or your account removes its cases and judgments.
