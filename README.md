# AI Alt Text Generator

A WordPress plugin that writes descriptive alt text for Media Library images using AI vision, with a free file-name fallback.

## Supported providers

| Provider | Default model | Get a key |
|---|---|---|
| Anthropic Claude | `claude-haiku-5-5` | console.anthropic.com |
| OpenAI | `gpt-4o-mini` | platform.openai.com |
| OpenRouter | `z-ai/glm-5.3-flash` (any vision model works) | openrouter.ai/keys |
| Google Gemini | `gemini-3.8-flash` | aistudio.google.com/apikey |
| DeepSeek | `deepseek-flash` | platform.deepseek.com |
| Z.ai (GLM, international) | `glm-5.3-flash` | z.ai |
| Zhipu BigModel (GLM, China) | `glm-5.3-flash` | bigmodel.cn |
| Custom OpenAI-compatible | you choose | Groq, Mistral, xAI, Together, Ollama, LM Studio… |
| File name only | none (free) | no key needed |

Every model can be changed in the settings; the chosen model must accept image input.

## Which provider should I use?

| Provider / model | Cost per 1,000 images* | Quality | Best for |
|---|---|---|---|
| **Claude Haiku 5.5** | ≈ $0.15–0.25 | Very good | **Recommended.** Best balance; keep Thinking off |
| DeepSeek Flash | ≈ $0.10–0.30 | Good | Among the cheapest; lower off-peak |
| Z.ai / Zhipu GLM-5.3 Flash | ≈ $0.20 | Good | Cheap alternative; Zhipu for servers in mainland China |
| Gemini 3.8 Flash | ≈ $1–3 | Very good | Already paying Google; always thinks a little |
| Claude Sonnet 5.5 | ≈ $3 | Excellent | Shop product photos where wording matters |
| OpenRouter | model price + fee | — | Try many models with one key |
| Custom / local (Ollama, LM Studio) | free (your hardware) | Varies | Images never leave your servers |
| File name only | free | Poor | Descriptively named files only |

\* Rough estimates from list prices in December 2026, for 1024px images with Thinking off. Check each provider's pricing page.

**Cheapest setup:** a "Flash" or "Haiku" model + Thinking off + Image size 768px.

## Settings

Every setting has a short guide under it in **Settings → AI Alt Text**.

| Setting | Default | What it does |
|---|---|---|
| Provider, API key, Model | Claude Haiku 5.5 | Each provider keeps its own key, model and endpoint. The model field suggests vision models but accepts any ID. |
| API endpoint | provider default | Override per provider to use a proxy, gateway, regional server or self-hosted API. Required for Custom. |
| Language / Target length | English / 125 | Output language and maximum characters. |
| Business context / Page context | empty / on | Helps the AI use your product and place names. |
| On upload | Background | Generate automatically for new uploads. |
| Thinking | **Off** | Stops reasoning models spending tokens (and your money) thinking. Rejected switches are retried without it. |
| Max answer tokens | 1024 | Upper limit per image, including thinking. You pay only for what is used. |
| Image size sent | 1024px | 512 / 768 / 1024 / 1568px. Smaller is cheaper. Transparent PNGs keep their transparency. |
| Request timeout | 60 s | Raise for slow local servers. |
| Retries | 1 | Extra tries on empty replies or temporary server errors. |
| Fallback | off | Use the file name when the AI fails. |
| Bulk speed | 2 | Images processed at once in the bulk tool. |

## Features

- **On upload:** alt text is generated automatically, in the background or during the upload. Existing alt text is never overwritten automatically.
- **Media Library (list view):** an "Alt text" column with Generate / Regenerate links, and a "Generate alt text (AI)" bulk action.
- **Media modal and edit screen:** a "Generate alt text" button that fills the Alt Text field.
- **Media → AI Alt Text:** bulk-generate for all images missing alt text (or all images), with a progress bar, results log, stop button and automatic retry on rate limits.
- **Settings → AI Alt Text:** provider, API key, model, language, target length, business context and a one-click test.
- **WP-CLI:** `wp ai-alt generate [--all] [--ids=1,2] [--force] [--limit=N] [--dry-run]`

## Install

1. Download this repository as a zip (Code → Download ZIP).
2. In WordPress: Plugins → Add New → Upload Plugin → choose the zip → Activate.
3. Settings → AI Alt Text: choose a provider and paste an API key.
4. Click **Run test**, then go to Media → AI Alt Text to fill in existing images.

To keep keys out of the database, define them in `wp-config.php` as `AIALT_<PROVIDER>_KEY`:

```php
define( 'AIALT_ANTHROPIC_KEY', 'sk-ant-...' );
define( 'AIALT_OPENROUTER_KEY', 'sk-or-...' );
define( 'AIALT_DEEPSEEK_KEY', 'sk-...' );
define( 'AIALT_ZAI_KEY', '...' );
// Also: AIALT_OPENAI_KEY, AIALT_GEMINI_KEY, AIALT_ZHIPU_KEY, AIALT_CUSTOM_KEY
```

## Notes

- Supports JPEG, PNG, GIF and WebP. The ~1024px "large" size is sent to keep requests small.
- Background mode uses WP-Cron, which runs on site visits.
- Images already inserted into posts keep the alt text they were inserted with.
- Error messages say why an image failed: answer limit reached, model refused, safety filter, bad key, and so on.

## Developer hooks

| Hook | Type | Arguments |
|---|---|---|
| `aialt_providers` | filter | `$providers` – add or change providers |
| `aialt_prompt` | filter | `$prompt, $attachment_id, $settings` |
| `aialt_request_body` | filter | `$body, $provider_id, $attachment_id` |
| `aialt_generated_alt` | filter | `$alt, $attachment_id` |
| `aialt_alt_saved` | action | `$attachment_id, $alt` |

Example: add a provider.

```php
add_filter( 'aialt_providers', function ( $p ) {
	$p['groq'] = array(
		'label' => 'Groq',
		'type'  => 'openai',
		'base'  => 'https://api.groq.com/openai/v1',
		'model' => 'your-vision-model-id',
	);
	return $p;
} );
```

## Changelog

**1.2.0** – Settings for Thinking, Max answer tokens, Image size, Timeout, Retries, Fallback and Bulk speed, each with a guide; provider cost guide; API endpoint override for every provider; model suggestions. Fixes "The AI returned an empty response" with Claude Haiku 5.5 (thinking used up the 300-token limit): thinking is now off and the limit is 1024 by default. Clear messages for refusals, safety filters and length limits. Transparent PNGs no longer get a black background.

**1.1.0** – Added OpenRouter, Google Gemini, DeepSeek, Z.ai and Zhipu (GLM), and custom OpenAI-compatible providers. Settings from 1.0 carry over.

**1.0.0** – First release.

## License

GPL-2.0-or-later
