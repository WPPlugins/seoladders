=== SEOLadders ===
Contributors: seoladders
Tags: seo, blogging, content, automation, publishing
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One-click connect to SEOLadders and auto-publish AI-generated, SEO-optimized articles straight to WordPress — no application passwords.

== Description ==

[SEOLadders](https://www.seoladders.com) is an AI-powered SEO platform that researches topics, writes SEO-optimized articles, and publishes them for you. This plugin is the WordPress destination for that content.

Instead of copying and pasting application passwords, you connect once with a pairing code. After that, every article you generate in SEOLadders lands on your site automatically — complete with a featured image, categories, tags, excerpt, and SEO meta description.

**What it does**

* **One-click connect** — pair with a single code. No application passwords, no REST credentials to manage.
* **Full articles, formatted** — posts arrive as native Gutenberg blocks (headings, lists, quotes, tables, images, embeds).
* **Featured images** — downloaded into your media library and set automatically.
* **Categories & tags** — matched to existing terms, or created for you.
* **SEO meta** — writes the meta title, description, and canonical for Yoast, Rank Math, and All in One SEO.
* **Site fixes**: when the SEOLadders audit finds a weak title, description, missing alt text or schema on any page, press Apply in SEOLadders and the plugin writes the fix. Every change can be undone.
* **You stay in control** — choose draft, pending, or publish; set a default category and author; disconnect any time.
* **Safe updates** — re-publishing an article updates the same post instead of creating duplicates, and never unpublishes a live post.

**How it works**

The plugin exposes a small, token-protected REST endpoint that only your SEOLadders account can reach. When you generate or approve an article, SEOLadders sends it to that endpoint and the plugin creates the post. Your content never passes through a third party beyond the connection you set up.

== External services ==

This plugin connects your WordPress site to **SEOLadders** (https://www.seoladders.com), the service that researches, writes, and delivers the articles this plugin publishes. A SEOLadders account is required — without a connection to SEOLadders the plugin does nothing on its own.

The plugin communicates with SEOLadders only in these cases:

* **When you connect (pairing).** After you paste a pairing code and click Connect, the plugin makes a one-time request to `https://www.seoladders.com/api/integrations/wordpress/register`. It sends: the pairing code you entered, your site URL, your site name, this plugin's REST endpoint URL, a randomly generated site secret (the token SEOLadders uses to authenticate future publish requests to your site), your WordPress version, and the plugin version. This links your site to your SEOLadders account.
* **When you disconnect.** The plugin makes a one-time request to the same endpoint with your site URL and site secret so SEOLadders can mark the connection as removed.
* **When SEOLadders publishes an article.** SEOLadders sends the article (title, content, images, categories, tags, excerpt and SEO meta) to this plugin's REST endpoint on your own site, authenticated with the site secret above. The plugin then creates or updates the matching post. Nothing about your site is sent back to SEOLadders during publishing.

The plugin makes no other external requests, and sends no data to any other service.

By connecting, you agree to the SEOLadders Terms of Service (https://www.seoladders.com/terms) and Privacy Policy (https://www.seoladders.com/privacy).

== Installation ==

1. Install and activate the plugin.
2. In WordPress, open **SEOLadders** in the admin menu.
3. In your [SEOLadders dashboard](https://www.seoladders.com), go to **CMS Integration**, choose **WordPress → Plugin**, and copy the pairing code.
4. Paste the code into the plugin and click **Connect**.
5. Pick how articles should publish (draft is the default) and you're done.

== Frequently Asked Questions ==

= Do I need a SEOLadders account? =

Yes. The plugin is the publishing destination for articles created in SEOLadders. You can start at https://www.seoladders.com.

= Does this need an application password? =

No. That's the point — pairing replaces application passwords entirely.

= Will re-publishing create duplicate posts? =

No. Each article is linked to its WordPress post, so updates edit the existing post.

= Which SEO plugins are supported? =

Yoast SEO, Rank Math, and All in One SEO. The meta title, description, and canonical are written for whichever you use.

= How do I disconnect? =

Open the SEOLadders admin page and click **Disconnect**. You can also revoke the connection from the SEOLadders dashboard. Your posts and media stay untouched.

== Screenshots ==

1. Settings → SEOLadders before connecting: paste the pairing code from your SEOLadders dashboard and click Connect. No application password required.
2. Once connected: the account it is paired to, the last article received, and a Disconnect button.
3. Publishing preferences — publish as draft, pending or published, honour the status set in SEOLadders, and pick a default category and author.
4. An article delivered by SEOLadders open in the block editor, with its featured image, headings, categories and tags already in place.

== Privacy ==

The plugin communicates only with the SEOLadders API (www.seoladders.com) that you connect to. It does not collect analytics or share your data with any other party. Uninstalling removes the plugin's settings but leaves all posts and media in place.

== Upgrade Notice ==

= 1.4.0 =
Lets you take an article SEOLadders published off your site from the SEOLadders dashboard. It becomes a draft; nothing is deleted.

= 1.3.0 =
Lets SEOLadders add the pages it drafts for you to WordPress as drafts, ready for you to lay out and publish.

= 1.1.0 =
Articles now follow the publish-or-draft setting you chose in SEOLadders. Previously they always arrived as drafts unless you changed a setting here, which meant auto-publish did not actually publish. Sites that have saved their preferences are unaffected.

== Changelog ==

= 1.4.0 =
* New: Unpublish. When you unpublish an article in SEOLadders, its post here becomes a draft (nothing is deleted), and publishing it again from SEOLadders puts the same post back. Only posts SEOLadders published can be changed this way.

= 1.3.0 =
* New: articles arrive with their schema (structured data), printed in the page head. On sites with no SEO plugin, the article's SEO title and meta description are now printed too.
* New: draft pages. When SEOLadders finds a topic your site has no page for, it can draft that page and add it to WordPress as a draft, with its title and description in your SEO plugin (Yoast SEO, Rank Math or All in One SEO) and its schema in place. It is never published: lay it out with your usual tools and publish it yourself.

= 1.2.0 =
* New: site fixes. When the SEOLadders site audit finds a missing or weak title, meta description, social tags, canonical, image alt text or schema on a page, you can press Apply in SEOLadders and the plugin writes it to that page. It uses your SEO plugin (Yoast SEO, Rank Math or All in One SEO) when one is active, and prints the tags itself when none is.
* New: SEOLadders can update your virtual robots.txt, serve an llms.txt file and add simple 301 redirects, each only when you press Apply.
* Every change returns the value it replaced, so you can undo it from SEOLadders. Pages built with Elementor, Divi, Bricks, Beaver Builder or Oxygen are never rewritten.

= 1.1.0 =
* Changed: the plugin now follows the publish-or-draft choice you made in SEOLadders by default, instead of overriding it with its own "Publish as" setting. Auto-publish is on as soon as a site is connected, so the old default quietly turned every automatically published article into a draft and left it there. SEOLadders is now the single switch: review mode holds an article, auto-publish puts it live.
* Note: sites that have saved their publishing preferences at least once keep exactly what they chose. Untick "Honor SEOLadders status" under Settings -> SEOLadders to hand the decision back to WordPress.

= 1.0.1 =
* Fixed: re-publishing an article now restores its featured image when the image file has gone missing from the uploads folder. The upload was previously skipped whenever the attachment record still looked correct, which left the post showing a broken image with no way to repair it.
* Tested against WordPress 7.1.

= 1.0.0 =
* Initial release: one-click pairing, article publishing with featured images, categories, tags, and SEO meta, and a publishing-preferences screen.
