# NeedToMe AI Chat for Drupal

NeedToMe AI Chat adds an AI consultant to your Drupal site. It answers visitors from the public pages and products you choose, and helps them send enquiries to your team by email or Telegram.

The module connects Drupal to a chat hosted at [kra.name](https://kra.name/), displays its widget, and synchronizes selected public Drupal content with the chat's knowledge base. You can connect an AI Worker account or use a chat's public key.

[Drupal.org project page](https://www.drupal.org/project/needtome_ai_chat) · [Issue queue](https://www.drupal.org/project/issues/needtome_ai_chat)

## Who it is for

- Service teams that want to answer recurring questions from their public pages.
- Drupal stores that want visitors to ask about products and send order or callback requests.
- Multilingual sites that need answers based on their public translations.

## What it can do

- Connect one or more chats through an AI Worker account or a public chat key.
- Choose the widget's appearance, colors, position, loading behavior, language, and the pages where it appears.
- Set the consultant's greeting, suggested questions, and other chat text for supported languages.
- Collect visitor contact details and deliver enquiries through the channels configured for the chat, including email and Telegram.
- Synchronize selected published Drupal content and public translations. Optional Drupal Commerce product synchronization is available when Commerce Product is installed.
- Schedule synchronization through Drupal cron or run it from the admin screen or Drush. The bundled admin interface includes setup, knowledge, channel, and usage screens and loads no remote executable administration code.

## How it works

1. Create a chat at kra.name and allow your Drupal site's domain in that chat's settings.
2. In Drupal, connect your kra.name account and select a chat, or enter that chat's public key.
3. Choose the widget's appearance and page rules, configure greetings and lead delivery, then enable the widget.
4. Choose which published content to synchronize. Page synchronization is enabled by default; Commerce product synchronization is optional and must be enabled separately.
5. Drupal cron queues scheduled synchronization. You can also start a sync from the admin screen or use the Drush command shown below.

## External service and data

kra.name hosts the chat, knowledge base, conversations, and lead delivery. A visitor's browser loads the widget from kra.name and sends the site's address and the public chat key used to select the chat. Visitor messages and any contact details they provide are sent to kra.name so it can generate replies, keep the conversation, and deliver enquiries. If enabled for the chat, voice recordings or files are also sent to the service.

Drupal sends the selected published translations that anonymous visitors can view. If Commerce synchronization is enabled, it also sends eligible public product translations. Unpublished or access-restricted content is excluded. Connecting an account sends the site address and administration requests to kra.name. OAuth uses PKCE; access and refresh tokens are encrypted with Drupal's site hash salt, and the account password is not stored in Drupal. This encryption protects the tokens if someone obtains a database copy alone; it does not protect them if `settings.php` or the site hash salt is also exposed.

Read the service's [terms](https://kra.name/offer/) and [privacy policy](https://kra.name/privacy/) for details about data handled by kra.name.

## Free start and optional paid features

The module is free software under the GNU General Public License, version 2 or any later version. A kra.name account is required to host the chat, knowledge base, and lead delivery; the service offers a free start. Service plans and optional features are managed for each chat at kra.name.

## Frequently asked questions

### Do I need a kra.name account?

Yes. The chat, knowledge base, conversations, and lead delivery use the kra.name service. You can connect your account or use a chat's public key. The module is free, and the service offers a free start.

### Will the widget slow down my site?

No. The widget loads in the mode you choose and communicates with kra.name from the visitor's browser.

### Can I place the chat inside a page?

Yes. Choose the **Inline** design, set its mount ID in the module, and add an element with that ID to the page content or template. Other pages can keep the floating chat button.

### Does the module work with a strict Content-Security-Policy?

When Drupal's CSP module is installed, NeedToMe AI Chat can add the widget's required sources to the policy. If your web server or proxy sets CSP headers, update those rules there.

### Is Drupal Commerce required?

No. Commerce Product is needed only if you want to synchronize products.

### What content is synchronized?

The module synchronizes selected published Drupal nodes as rendered for visitors, including their public translations. It can also synchronize eligible public Commerce product translations when that option is enabled. Unpublished and access-restricted content is excluded.

### What does the chat answer from?

It uses the consultant's knowledge base. You can manage other knowledge sources and questions and answers through kra.name. General answers depend on the consultant and its service settings; add prices, terms, and contacts to the knowledge base.

### Does the module understand Drupal fields?

It synchronizes fields that appear in the public node's rendered full view for the selected content types. It does not export unpublished or access-restricted content.

### Where are visitor conversations stored?

At kra.name, not Drupal. The module stores its Drupal settings and connection data, but it does not store the conversations.

### How can I run synchronization?

Drupal cron queues scheduled checks. You can also use **Sync now** in the administration screen or run Drush commands.

### Are all service features free?

A free start is available. Service plans and optional features are managed per chat at kra.name.

### Can I configure the chat without visiting kra.name?

Once connected, you can configure supported chat and widget settings, knowledge synchronization, lead delivery, and usage information from the Drupal admin page. Creating an account or chat and managing service-side sources or integrations may require the kra.name panel.

## Requirements and installation

- Drupal 10.3, 11, or 12 (Drupal 12 needs PHP 8.5).
- PHP 8.1 or newer with cURL, JSON, DOM, and OpenSSL or sodium.
- A kra.name account. Drupal Commerce Product is optional and is needed only for product synchronization.
- Drupal 10.3 and 11 use Drush 12 or 13 for command-line synchronization. Drupal 12 provides its core CLI; Drush 13 can also run the command. Drush 15 sites use the Drupal core CLI command.

From the Drupal site root, install and enable the module with Composer and Drush:

```sh
composer require drupal/needtome_ai_chat
drush en needtome_ai_chat -y
```

You can also enable the module from **Extend**. Then open **Configuration → Web services → NeedToMe AI Chat**, connect the account or enter the public chat key, and select the chat.

To preview or run a synchronization with Drupal 12's core CLI:

```sh
vendor/bin/dr needtome-ai-chat:sync --dry-run
vendor/bin/dr needtome-ai-chat:sync --dry-run --pages --products
vendor/bin/dr needtome-ai-chat:sync --force --pages
```

With Drush 12 or 13, use the existing command name:

```sh
drush needtome_ai_chat:sync --dry-run
drush needtome_ai_chat:sync --dry-run --pages --products
drush needtome_ai_chat:sync --force --pages
```

## Rebuilding the bundled admin interface

The editable JavaScript, CSS, plural rules, and English, Russian, and Ukrainian translations are included under `assets/src`. They are mirrored from `integrations/shared-admin-ui/src`. After updating those source files, run `node assets/build.mjs` from the module root to rebuild `assets/aiwc-admin.js`, `assets/aiwc-admin.css`, `assets/aiwc-loader.js`, and `assets/manifest.json`. The build uses Node.js built-ins and needs no npm dependencies.

## Demo

[drupal.kra.name](https://drupal.kra.name/)

## AI disclosure

AI coding assistants helped prepare parts of this module's code, tests, and documentation under maintainer direction. The maintainers review changes, are responsible for the code and its licensing, and use automated checks including PHPUnit, PHPStan, PHPCS with Drupal and DrupalPractice standards, and drupal.org GitLab CI as part of the release process.
