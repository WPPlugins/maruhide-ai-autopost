=== Maruhide Postkeeper - AI Auto-Post & Recovery ===
Contributors: maruhidedev
Tags: ai, auto-post, scheduled-posts, content-generator, automation
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Japanese AI articles saved as drafts for review, with auto-retry and recovery of missed scheduled posts. Your own Claude/OpenAI key. All free.

== Description ==

**Maruhide Postkeeper** generates **Japanese** blog articles with AI and takes care of what happens *after* generation: drafts for human review, retrying when the AI API call fails, and publishing scheduled posts that missed their publish time. Use your own Anthropic (Claude) or OpenAI key (BYOK), or — on WordPress 7.0 and later — the AI provider you connected in **Settings → Connectors**.

**Every feature is free to use.** There is no license key, no locked feature, and no usage limit inside the plugin.

**Articles are written in Japanese.** The built-in prompt produces Japanese articles (about 2,000+ characters, H2/H3 structure). Other languages are not supported yet.

= Key features =
* **AI article generation** — Anthropic (Claude) or OpenAI with your own key, or the WordPress AI Client (WordPress 7.0+).
* **Drafts for review by default** — articles are saved as drafts and labelled as AI-generated, so a person checks them before they go live.
* **Daily generation** — one article at your chosen time, via WP-Cron.
* **Automatic retry** — a temporary API error is retried up to 3 times (after 60 and 120 seconds). Errors that a retry cannot fix (wrong key, unknown model name) are logged instead.
* **No cut-off articles** — if the AI stops at its output limit, the incomplete article is not saved and the reason is logged.
* **Missed-publish recovery** — every hour, scheduled posts still marked "Scheduled" after their publish time are published. You can limit this to posts created by this plugin.
* **Eyecatch (featured image)** — a title card is generated with GD. A Japanese font (BIZ UDGothic) is bundled, so Japanese titles render as-is.
* **Measurement** — success rate, retries and recovered posts are recorded and can be exported as CSV.

= 日本語 =

AIで**日本語の記事**を生成し、生成した後の運用――下書きでのレビュー、API失敗時の自動リトライ、予約投稿の公開漏れの自動公開――までを面倒みるプラグインです。すべての機能を無料で、制限なくご利用いただけます。

* **既定は下書き保存**：AI生成の開示ラベルを付けて下書きに保存し、人が確認してから公開します。
* **BYOK（Bring Your Own Key）**：ご自身の Anthropic (Claude) / OpenAI のAPIキーを使用。WordPress 7.0 以降なら「設定 > コネクタ」のAIプロバイダも使えます。キーはご自身のサイト内にのみ保存され、開発元は受け取りません。
* **自動リトライ**：一時的なAPIエラーは最大3回まで再試行。キー違い・モデル名違いなど再試行で直らない失敗はログに理由を残します。
* **途中で切れた記事を保存しない**：AIが出力上限で止まった場合は保存せず、理由をログに残します。
* **公開漏れの自動公開**：1時間ごとに、予約時刻を過ぎても「予約済み」のまま残った投稿を公開します（対象を本プラグイン作成分に限定することもできます）。
* **アイキャッチ自動生成**：日本語フォント（BIZ UDゴシック）同梱。

== External services ==

This plugin connects to the following external services. **Understand what data is sent before you use each feature.**

1. **Anthropic API** (api.anthropic.com) — used only when you select "Anthropic" as the provider and start a generation.
   * Data sent: the generation prompt (your configured keyword) and your Anthropic API key.
   * Purpose: generating the article body.
   * Terms / Privacy: https://www.anthropic.com/legal/aup , https://www.anthropic.com/legal/privacy

2. **OpenAI API** (api.openai.com) — used only when you select "OpenAI" as the provider and start a generation.
   * Data sent: the generation prompt and your OpenAI API key.
   * Purpose: generating the article body.
   * Terms / Privacy: https://openai.com/policies/usage-policies/ , https://openai.com/policies/privacy-policy/

3. **WordPress AI Client** (WordPress 7.0+) — used only when you select "WordPress AI" as the provider. The prompt is sent through WordPress core to the AI provider you connected in Settings → Connectors, under that provider's terms. This plugin does not handle that provider's credentials.

No article content or API keys are ever sent to the plugin author's own servers.

== Frequently Asked Questions ==

= Is this plugin free? =
Yes. Every feature — manual and daily generation, auto-retry, missed-publish recovery, scheduled publishing, and the eyecatch generator — is free to use. This plugin has no license key, usage limit or locked feature. You only pay your own AI provider for generation.

= Is there a paid version? =
There is an optional, separately sold add-on, "Maruhide Postkeeper Pro" (custom posting slots per weekday and automatic related-post internal links). It is not required: every feature of this free plugin keeps working without it. Details: https://maruhide.online/postkeeper-pro/

= Which languages are articles written in? =
Japanese only. The built-in prompt is written for Japanese articles (about 2,000+ characters with H2/H3 headings). Other languages are not supported yet.

= Is my API key sent to the plugin author? =
No. Your key is stored only in your site's database and is sent only to the AI provider you configured (Anthropic or OpenAI) at generation time.

= How is my API key stored? =
In this plugin's settings row in your site database (wp_options), without encryption. Anyone with database or administrator access to your site can read it, so keep database backups private. If you use "WordPress AI", the key is managed by WordPress core in Settings → Connectors instead.

= Are generated articles published automatically? =
By default, "draft / review mode" is on, so articles are saved as drafts for a person to review before publishing. You can turn on daily generation and scheduled publishing in the settings.

= Which models can I use? =
Any current model name accepted by your provider's API, entered in the settings. The default is `claude-sonnet-5-5`. Providers retire old models from time to time; if the log says the model name was not found, change it to a current model.

= What exactly does "missed-publish recovery" do? =
Every hour it looks for posts still marked "Scheduled" (status `future`) whose publish time has passed, and publishes them with `wp_publish_post()`. By default this covers all standard posts on the site, as in earlier versions. In the settings you can limit it to posts created by this plugin (posts created before 0.6.0 are not marked and will then be skipped).

= Does it work if WP-Cron is disabled? =
Daily generation and the hourly recovery run on WP-Cron events. If you disable WP-Cron, run wp-cron.php from a real server cron job. If Action Scheduler is installed, generation jobs use it automatically.

= How much does each article cost? =
It depends on the model and your provider's pricing. Each request allows up to 16,000 output tokens; in the developer's tests a Japanese article used roughly 2,700–5,400 output tokens. The plugin itself is free.

= Why was an article not saved? =
Check the generation log on the settings page. Common reasons: the API key or billing was not accepted, the model name is not available, or the AI stopped at its output limit (the incomplete article is not saved).

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` and activate it, or install it from the Plugins screen.
2. Go to **Settings → AI自動投稿** (the settings screen is in Japanese).
3. Choose your provider (Anthropic, OpenAI, or WordPress AI on 7.0+). For Anthropic or OpenAI, enter **your own** API key and a model name.
4. Add one keyword per line, then use "今すぐ生成" (Generate now) to test, or enable daily generation.

== Screenshots ==

1. Settings - API (BYOK). Choose Anthropic (Claude) or OpenAI and enter your own API key; the key is stored only inside your own site.
2. Content settings - keywords (one per line), publish time, and automatic eyecatch (featured image) generation.
3. Compliance & automation - the AI-disclosure label and draft/review mode are enabled by default; daily auto-generation can be turned on.
4. Measurement summary from the developer's own dogfooding site - generated/succeeded counts, success rate, auto-retry and missed-publish recovery.
5. A generated draft (preview) - the Japanese article title and the automatically generated eyecatch.
6. The end of the same draft - H2 sections, summary, and the AI-generated disclosure label added by default.

== Credits ==

* Bundled font: **BIZ UDGothic** (Morisawa / The BIZ UDGothic Project), licensed under the SIL Open Font License 1.1. See `assets/OFL.txt`.

== Changelog ==

= 0.6.1 - 2026-12-20 =
* The settings page shows one line about the optional paid add-on, with a link. It is hidden when the add-on is active. No feature of this plugin was changed or limited.
* FAQ: added "Is there a paid version?".
* Tested up to WordPress 7.2.

= 0.6.0 - 2026-10-30 =
* Articles that stop at the AI's output limit are no longer saved; the reason is logged. Output limit raised to 16,000 tokens and request timeout to 300 seconds.
* Fixed: responses that start with a "thinking" block (current Claude models) were treated as empty.
* New: "WordPress AI" provider that uses the WordPress 7.0+ AI Client and Settings → Connectors.
* Errors that a retry cannot fix (API key, model name, output limit) are no longer retried.
* OpenAI requests now send `max_completion_tokens`.
* Default model changed to `claude-sonnet-5-5` for new installs (existing settings are kept).
* Missed-publish recovery: option to limit it to posts created by this plugin; no longer stops at 50 posts per run.
* Readme now states that articles are written in Japanese and describes the retry behaviour accurately.

= 0.5.0 - 2026-07-12 =
* All features are now free and fully functional — removed the license gating on daily auto-generation, auto-retry, missed-publish recovery and scheduled publishing.
* Removed the bundled licensing SDK and the developer unlock toggle.
* Renamed to "Maruhide Postkeeper - AI Auto-Post & Recovery" for a distinctive display name.

= 0.4.7 =
* Eyecatch redesign: gradient card, centered layout with crop-tolerant safe zone (survives theme featured-image aspect cropping), auto-fitting title, site-name label.
* Bundled Japanese OFL font (BIZ UDGothic) so eyecatch titles render in Japanese out of the box.
* Measurement/log layer moved to a dedicated table (concurrency-safe; fixes lost counts under rapid use). Success-rate summary + CSV export.
* Hardening for WordPress.org guidelines: prepared/escaped output, nonces and capability checks, external-service disclosure.

= 0.1.0 =
* Initial scaffold: settings screen (BYOK / content / compliance).

== Upgrade Notice ==

= 0.6.1 =
Adds one information line about the optional paid add-on on the settings page. No change to features.

= 0.6.0 =
Prevents cut-off articles from being saved and fixes empty responses with current Claude models. Adds WordPress AI (7.0+) support.
