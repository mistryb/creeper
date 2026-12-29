---
paths:
  - 'app/Actions/*SampleCreep*.php'
  - app/Ai/SampleKey.php
  - app/Ai/SampleSearch.php
  - 'app/Ai/Agents/Sample*.php'
  - app/Jobs/RunSampleCreep.php
  - config/sample.php
  - 'resources/js/components/marketing/{sample-creep,creep-screen,creep-field}.tsx'
  - resources/js/hooks/use-read-tracking.ts
---

# Landing page sample creep

## Strangers spend our money here, so every limit is checked before the model is
The key belongs to the account named in `SAMPLE_KEY_OWNER`. The environment names an account, never a key. No owner, or no key for `SAMPLE_PROVIDER`, means the landing page has no form.

`StartSampleCreep` checks for a creep to reuse, then the per-visitor, per-day and at-once limits, and writes the row, all under one cache lock. Checking outside the lock lets a burst through. A failed creep still counts towards the day, because it still cost money.

## Check the search cap before changing SAMPLE_PROVIDER
The sample runs on OpenRouter. laravel/ai v0.11 passes `max_uses` to OpenRouter and Anthropic, and silently drops it for OpenAI and Gemini. The model is pinned because the SDK's own "cheapest" can be an older, dearer one, and its name is the provider's own spelling, so the two settings change together.

Always name a search engine on OpenRouter (`SampleSearch`). Left to `auto` it uses the model maker's own search, which costs ten times as much for Claude and drops the cap for every maker except Anthropic.

## Umami gets the domain and never the URL
A pasted URL can hold a token or an email address, so only the host is kept and sent. Outcome and reading events go through `trackEventOnce`, keyed by creep, so a reload does not count twice. `sample-creep-completed` is only sent by the visitor who started the run. A hidden tab is not a reader, so testing read events in a headless browser needs the tab brought to the front.

Umami counts how often each text value was sent, but shows a number only as a sum, average and median. So a milestone or a label is sent as text (`percent: '25'`), and only a real quantity, like how long a run took, is sent as a number. Leave a number out when it is not known; a zero spoils the average.

## The creep's screen promises only what the product does
The pitch after a creep names three things an account can change: when it is emailed (every morning or Monday), which competitors are followed, and what Creeper is told about the company and each competitor. If one of those goes, the copy goes too. While a creep runs, the page knows only whether competitors have been found yet, so it never shows a progress bar or ticks off a competitor.

The bug and its grid are one canvas on one animation frame. Everything else that moves is a transform or an opacity, and all of it stands still under `prefers-reduced-motion`.
