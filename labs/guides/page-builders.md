# Editing a page made with a page builder

A page a builder owns is not ordinary content. `wp_get_post` says so in `builder` and `builder_note`. Follow the note: it names the tools that work on this site.

## The steps, on every builder

1. Read the page with `wp_builder_get_page`. Keep its `hash`, and the `id` of the elements you need.
2. Read one element in full with `wp_builder_get_element` before changing more than its text.
3. Change one thing at a time, and pass `if_hash` so a page someone else edited meanwhile is not overwritten.
4. Read the page again after a change that adds, moves or removes something: ids can change (on Divi, WPBakery and Avada an id is the element's position).
5. Check what visitors get with `wp_get_rendered` when the change matters.

## Which tool for what

- A text (heading, paragraph, button label): `wp_builder_update_text`, with `old_text` set to the text you read.
- The same words in many places of one page: `wp_builder_replace_text`, first with `dry_run`.
- A link, an image, a colour, a size: `wp_builder_update_settings`. Setting names are the builder's own: read the element first, never guess one.
- A new element: `wp_builder_insert_element`. The safest way is `copy_from` an element that already looks right, then change its text.
- A new page: `wp_builder_create_page` with `copy_from` a page whose layout fits. It is always a draft.

## What never to do

- Do not use `wp_update_post`, `wp_write_blocks` or `wp_alter_post` on the content of such a page: they are refused, because they would change nothing visible or lose the design.
- Do not write the builder's custom fields with `wp_update_post_meta`.
- Do not invent an element type or a setting. Copy the shape of one that exists on the site.

## Builders with their own tools

Bricks, Breakdance, Oxygen and SiteOrigin bring their own tools and their own guide (`bricks_start-here`, `breakdance_get-instructions`). Use those, not the `wp_builder_` tools. A warning `untested_version` in an answer means the builder is newer than the version these tools were tested with: go one small change at a time and check the result.
