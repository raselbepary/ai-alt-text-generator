# AI Alt Text Generator

A WordPress plugin that writes descriptive alt text for Media Library images using AI vision (Anthropic Claude or OpenAI), with a free file-name fallback.

## Features

- **On upload:** alt text is generated automatically, in the background or during the upload. Existing alt text is never overwritten automatically.
- **Media Library (list view):** an "Alt text" column with Generate / Regenerate links, and a "Generate alt text (AI)" bulk action.
- **Media modal and edit screen:** a "Generate alt text" button that fills the Alt Text field.
- **Media → AI Alt Text:** bulk-generate for all images missing alt text (or all images), with a progress bar, results log, stop button and automatic retry on rate limits.
- **Settings → AI Alt Text:** provider, API key, model, language, target length, business context and a one-click test.
- **WP-CLI:** `wp ai-alt generate [--all] [--ids=1,2] [--force] [--limit=N] [--dry-run]`

## Install

1. Download this repository as a zip (Code → Download ZIP), or zip the `ai-alt-text-generator` folder.
2. In WordPress: Plugins → Add New → Upload Plugin → choose the zip → Activate.
3. Settings → AI Alt Text: choose a provider and paste an API key.
4. Click **Run test**, then go to Media → AI Alt Text to fill in existing images.

To keep keys out of the database, add to `wp-config.php`:

```php
define( 'AIALT_ANTHROPIC_KEY', 'sk-ant-...' );
define( 'AIALT_OPENAI_KEY', 'sk-...' );
```

## Notes

- Supports JPEG, PNG, GIF and WebP. The ~1024px "large" size is sent to keep requests small.
- Background mode uses WP-Cron, which runs on site visits.
- Images already inserted into posts keep the alt text they were inserted with.

## Developer hooks

| Hook | Type | Arguments |
|---|---|---|
| `aialt_prompt` | filter | `$prompt, $attachment_id, $settings` |
| `aialt_generated_alt` | filter | `$alt, $attachment_id` |
| `aialt_alt_saved` | action | `$attachment_id, $alt` |

## License

GPL-2.0-or-later
