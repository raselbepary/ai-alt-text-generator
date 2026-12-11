=== AI Alt Text Generator ===
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Writes descriptive alt text for Media Library images using AI vision (Anthropic Claude or OpenAI), with a free file-name fallback.

== Features ==

* New uploads: alt text is generated automatically (in the background, or during the upload). Images that already have alt text are never overwritten automatically.
* Media → Library (list view): an "Alt text" column showing current alt text with a Generate / Regenerate link, plus a "Generate alt text (AI)" bulk action.
* Media modal and attachment edit screen: a "Generate alt text" button that fills in the Alt Text field.
* Media → AI Alt Text: bulk-generate for every image missing alt text (or all images), with a progress bar, a results log, a stop button and automatic retry on rate limits.
* Settings → AI Alt Text: provider, API key, model, language, target length, business context, and a one-click test.
* WP-CLI: `wp ai-alt generate`, `wp ai-alt generate --all`, `wp ai-alt generate --ids=12,34 --force --dry-run`.

== Installation ==

1. Plugins → Add New → Upload Plugin, choose the zip, then Activate.
2. Settings → AI Alt Text: choose a provider and paste your API key (Anthropic: console.anthropic.com, OpenAI: platform.openai.com).
3. Click "Run test" to check it works on your latest image.
4. Media → AI Alt Text → "Generate alt text" to fill in existing images.

Optional: keep keys out of the database by adding to wp-config.php:
  define( 'AIALT_ANTHROPIC_KEY', 'sk-ant-...' );
  define( 'AIALT_OPENAI_KEY', 'sk-...' );

== Notes ==

* Supported formats: JPEG, PNG, GIF, WebP. SVGs and other files are skipped.
* The plugin sends the "large" (~1024px) version of each image to keep requests small and cheap.
* Background mode uses WP-Cron, which runs when your site gets visits. If WP-Cron is disabled, use "during the upload" mode or the bulk page.
* The alt text is stored in the standard WordPress field, so themes, page builders and SEO plugins pick it up. Images already inserted into posts keep whatever alt they were inserted with; the block editor copies alt text at insert time.

== Developer hooks ==

* `aialt_prompt` (filter): change the prompt. Args: $prompt, $attachment_id, $settings.
* `aialt_generated_alt` (filter): adjust the alt text before it is saved. Args: $alt, $attachment_id.
* `aialt_alt_saved` (action): runs after alt text is saved. Args: $attachment_id, $alt.
