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
- Reasoning models spend tokens thinking first; "flash"/"mini"/"haiku" models are faster and cheaper for alt text.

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

**1.1.0** – Added OpenRouter, Google Gemini, DeepSeek, Z.ai and Zhipu (GLM), and custom OpenAI-compatible providers. Settings from 1.0 carry over.

**1.0.0** – First release.

## License

GPL-2.0-or-later
