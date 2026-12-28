---
paths:
  - 'app/Actions/*SampleCreep*.php'
  - app/Ai/SampleKey.php
  - 'app/Ai/Agents/Sample*.php'
  - app/Jobs/RunSampleCreep.php
  - config/sample.php
  - resources/js/components/marketing/sample-creep.tsx
  - resources/js/hooks/use-read-tracking.ts
---

# Landing page sample creep

## Strangers spend our money here, so every limit is checked before the model is
The key belongs to the account named in `SAMPLE_KEY_OWNER`. The environment names an account, never a key. No owner, or no key for `SAMPLE_PROVIDER`, means the landing page has no form.

`StartSampleCreep` checks for a creep to reuse, then the per-visitor, per-day and at-once limits, and writes the row, all under one cache lock. Checking outside the lock lets a burst through. A failed creep still counts towards the day, because it still cost money.

## Check the search cap before changing SAMPLE_PROVIDER
Web searches cost far more than tokens on a small model. laravel/ai v0.11 passes `max_uses` to Anthropic and OpenRouter, and silently drops it for OpenAI and Gemini. The model is pinned because the SDK's own "cheapest" can be an older, dearer one.

## Umami gets the domain and never the URL
A pasted URL can hold a token or an email address, so only the host is kept and sent. Outcome and reading events go through `trackEventOnce`, keyed by creep, so a reload does not count twice. `sample-creep-completed` is only sent by the visitor who started the run. A hidden tab is not a reader, so testing read events in a headless browser needs the tab brought to the front.
