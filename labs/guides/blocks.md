# The block editor

Ordinary WordPress pages are made of blocks. Read them with `wp_get_blocks` and change them with `wp_edit_blocks`, which edits one block and leaves the rest of the page exactly as it was.

## The steps

1. `wp_get_blocks` gives an outline: each block with its path (`2`, `2.0`), its type and its text, plus a `hash`.
2. `wp_edit_blocks` takes operations on those paths: `update` (search and replace, a new block, or attributes), `insert`, `move`, `delete`. Paths always refer to the outline you read. Pass `if_hash`, and `dry_run` first when unsure.
3. To lay out a whole new page, `wp_write_blocks` takes simple specs (heading, paragraph, list, image, buttons, columns, group). For plain prose, `wp_create_post` with Markdown is simpler.
4. `wp_list_block_patterns` and `wp_insert_block_pattern` bring ready-made sections that match the theme.

## Good habits

- To change what a heading or a paragraph says, replace the block or use search and replace. Changing only its attributes leaves the old text in the markup, and the editor then marks the block as invalid.
- Blocks from plugins (Kadence, Spectra, GenerateBlocks) keep their text and design in their attributes: read one in full with `wp_get_blocks` and its path before changing it, and prefer search and replace for text.
- Templates, template parts and menus of a block theme are edited the same way, after `wp_get_templates` / `wp_open_template` or `wp_get_menus`.
