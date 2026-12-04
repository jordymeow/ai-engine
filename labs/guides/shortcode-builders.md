# Divi (classic), WPBakery, Avada and Flatsome

On these builders the page content is the layout itself, written as nested shortcodes: a section or container, a row, columns, then the modules.

| Builder | Prefix | Skeleton |
|---|---|---|
| Divi (classic) | `et_pb_` | `[et_pb_section][et_pb_row][et_pb_column type="4_4"] ... [/et_pb_column][/et_pb_row][/et_pb_section]` |
| WPBakery | `vc_` | `[vc_row][vc_column] ... [/vc_column][/vc_row]` |
| Avada | `fusion_` | `[fusion_builder_container][fusion_builder_row][fusion_builder_column type="1_1"] ... [/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]` |
| Flatsome | `ux_` | varies: read the page |

## Elements

- An element's id is its position in the tree (`0.1.2`). It changes when something is added, moved or removed before it: read the page again after such a change.
- An element's settings are its shortcode attributes, all text. A new element is given as markup, a string, in the shape `wp_builder_get_element` shows.
- The text of an element is either between its tags (`[vc_column_text]<p>Hello</p>[/vc_column_text]`) or in an attribute (`[vc_custom_heading text="Hello"]`). `wp_builder_update_text` handles both, and asks for `key` when an element has several.

## Good habits

- Some attribute values are encoded (WPBakery links look like `url:https%3A%2F%2Fexample.com`, and its `css` attribute holds generated CSS). Keep the encoding you read, and leave `css` alone.
- Modules differ from one site to another (add-ons, versions). Never write a module from memory: copy one from the site with `copy_from`.
- Keep the skeleton: a module outside a column, or a column outside a row, breaks the layout in the builder.

Divi 5 is different: its pages are made of blocks (`divi/section`, `divi/text`), with the text inside the block's settings. There, `wp_builder_update_text` needs `old_text`, and a new element is given as block markup copied from `wp_builder_get_element`.
