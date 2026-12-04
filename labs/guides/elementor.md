# Elementor

An Elementor page is a tree: containers (or, on older pages, sections and columns) holding widgets. `post_content` is only a copy. Every change is saved through Elementor itself, which rebuilds the page's CSS and keeps a revision.

## Elements

- An element is JSON: `{ "elType": "widget", "widgetType": "heading", "settings": { "title": "Hello" } }`. A container is `{ "elType": "container", "settings": {}, "elements": [ ... ] }`.
- A widget must sit inside a container or a column: give `target_id` and `position` when you add one.
- Ids are short codes given by Elementor. A copied or added element gets a new id: read the page again to see it.

## Where the text lives

| Widget | Setting |
|---|---|
| heading | `title` |
| text-editor | `editor` (HTML) |
| button | `text`, and the link in `link.url` |
| image | `image.url`, `image.id`, and `caption` |
| icon-box, image-box | `title_text`, `description_text` |

`wp_builder_update_text` finds the setting by itself when the widget has one text. With several, it names them: pass `key`.

## Good habits

- To add a section that matches the site, copy an existing container with `copy_from`, then change its texts one by one.
- A link is an object: `{ "link": { "url": "https://...", "is_external": "", "nofollow": "" } }`.
- Responsive values have their own settings (`title_tablet`, `align_mobile`): read the element to see which exist.
- Global colours and fonts appear under `__globals__`. Leave them as they are unless asked to change the design.
