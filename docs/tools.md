# Tools

The **Taxonomies** menu has nine tools. Two manage the plugin's settings, and the others work on terms:

| Tool | Purpose |
| ---- | ------- |
| [Taxonomy List Order](#taxonomy-list-order) | Orders the taxonomy columns of the admin post lists. |
| [Configuration Export/Import](#configuration-exportimport) | Saves all the plugin's settings to a file, or loads them from one. |
| [Rename Taxonomy Slug](#rename-taxonomy-slug) | Renames a taxonomy defined by the plugin, keeping its terms and their posts. |
| [Terms Import](#terms-import) | Adds a list of terms to a taxonomy. |
| [Terms Migrate](#terms-migrate) | Copies the terms of one taxonomy, ready to import into another. |
| [Terms Merge](#terms-merge) | Merges several terms of a taxonomy into one. |
| [Terms Move](#terms-move) | Moves terms to another taxonomy, with their posts. |
| [Unused Terms](#unused-terms) | Finds the terms that no post has, and deletes them. |
| [Term Redirects](#term-redirects) | Lists the redirects from the old addresses of terms, and removes them. |

The term tools work with any public taxonomy, not only those defined by the plugin. They check the user's capabilities for each taxonomy: taxonomies that the user may not change are listed but cannot be chosen. Administrators normally have all the capabilities needed.

WordPress and some hosts cache term data. The tools clear WordPress's own term caches, but other caches may show the old terms for a while.

The examples are from the [demo site](example.md).

## Taxonomy List Order

When a post type has several taxonomies, the admin list of its posts has a column for each, in the order the taxonomies were registered. This tool changes that order.

![Taxonomy List Order](../images/list-order.png)

There is a tab for each post type with more than one taxonomy. Drag the taxonomies into the order you want, or use each taxonomy's **Move up** and **Move down** buttons (these work with the keyboard, and screen readers announce the new position), then click **Save these orderings**. The demo orders the Posts columns as Genres, Topics, Sections, Audiences, Colours, Categories, Tags (see [the Posts list](post-editing.md#the-admin-post-lists)).

Only the order of the taxonomy columns changes: they stay in the same place among the other columns. The menu item is only shown when a post type has more than one taxonomy.

## Configuration Export/Import

![Configuration Export/Import](../images/config.png)

**Export config file** downloads all the plugin's settings as a JSON file: the taxonomies it defines, the extra functions of other taxonomies, and the list orders. Before exporting, you can drag the taxonomies (or use their **Move up** and **Move down** buttons) into the order you want them listed after an import.

**Import config file** loads such a file, for example a backup, or the settings of another site:

![Importing a configuration](../images/config-import.png)

Choose the file and click the button. The import **replaces** all the current settings, so export them first if you may need them again. Terms and posts are not changed.

The file is checked before it is loaded:

- A taxonomy whose settings are not valid (for example an invalid name or setting, a name already used by WordPress or another plugin, or a [REST name that clashes](taxonomies.md#rest)) is not imported. The others are, and a notice lists the taxonomies left out and why.
- Settings that the plugin does not use are ignored, and a notice gives their number.
- If nothing in the file can be used, nothing is imported and the current settings are kept.

Files exported by versions of the plugin before 4.0 cannot be imported.

## Rename Taxonomy Slug

This tool changes the name (slug) of a taxonomy defined by the plugin. Its terms and their links to posts are moved to the new name. It is only shown once the plugin defines a taxonomy.

![Rename Taxonomy Slug](../images/rename.png)

Choose the taxonomy. The screen shows the post types that use it and its current name, query var and, if it uses rewrite, its rewrite slug. Enter the **New Slug**: up to 32 lowercase letters, numbers, dashes and underscores, not used by another taxonomy. If the taxonomy has no REST Base, the new slug must also not [clash in the REST API](taxonomies.md#rest). The query var and rewrite slug can be changed at the same time; an empty query var takes the new name. Then click **Rename Taxonomy slug**.

Code or themes that use the old name must be changed by hand. When the addresses of its term pages change, **Redirect the old addresses of the terms to the new ones** (ticked by default) keeps the old links working: see [Term Redirects](#term-redirects).

## Terms Import

This tool creates terms in a taxonomy from a list, one term per line. The terms are not linked to any posts.

![Terms Import](../images/terms-import.png)

1. Choose the taxonomy.
2. Choose how the list shows the hierarchy:
   - **No hierarchy**: every line is a term at the top level (the only choice for a flat taxonomy).
   - **Hierarchy uses space for levels** or **Hierarchy uses tab for levels**: each extra leading space or tab puts the term one level below the line before it.
3. Enter the terms, and click **Import these words as terms**.

With **Hierarchy uses tab for levels**, the Tab key types a tab in the list. To leave the list with the keyboard, press **Escape** and then **Tab**, or press **Shift+Tab**. With the other choices, the Tab key moves on as usual, so the space choice is the easier one to type with a keyboard alone.

Each term's slug is made from its name, with no description; change them on the taxonomy's terms screen if needed.

A line that names an existing term, by name or by slug, is not created again. Use this to add terms under an existing term: enter that term without an indent, followed by the new terms indented below it. In the example above, Music and Art already exist in the demo's Genres, so the import adds Classical, Baroque and Romantic under Music, and Photography under Art:

![Terms Import result](../images/terms-import-done.png)

The result gives the number of lines processed and terms created, and lists any line that was skipped, with its line number and the reason.

## Terms Migrate

This tool copies the terms of one taxonomy into another, in two steps. It does not change the existing terms or their posts.

![Terms Migrate](../images/terms-migrate.png)

1. Tick **Copy From** on the taxonomy whose terms you want, and **Copy To** on the taxonomy to receive them, then click **Copy Terms**. Here the demo's Genres are copied to Categories:

   ![Choosing the taxonomies](../images/terms-migrate-choose.png)

2. A [Terms Import](#terms-import) form is shown, with the list of terms filled in. When both taxonomies are hierarchical, the list keeps the hierarchy; otherwise it is a simple alphabetical list. Edit the list as you wish, then click **Import these words as terms**.

   ![The terms ready to import](../images/terms-migrate-result.png)

To move the terms with their posts, rather than copy them, use [Terms Move](#terms-move).

## Terms Merge

This tool merges one or more terms of a taxonomy (the *source* terms) into another term (the *destination*). Posts with a source term are given the destination term instead, and the source terms are deleted. It works in steps. Here the demo's Colour Cyan is merged into Blue.

1. Choose the taxonomy and click **Select Taxonomy**.

   ![Choose the taxonomy](../images/terms-merge-1.png)

2. Choose the destination term and click **Select Destination Term**.

   ![Choose the destination term](../images/terms-merge-2.png)

3. Tick the source terms and click **Select Source Term(s)**.

   ![Choose the source terms](../images/terms-merge-3.png)

4. Check the summary and click **Confirm Action**.

   ![Confirm the merge](../images/terms-merge-4.png)

5. The result shows the number of posts changed and the new count of the destination term.

   ![The result](../images/terms-merge-5.png)

Before you confirm, the summary may ask two more questions:

- **Child terms of the source terms**: move them under the destination term (the default), or up a level, under the source term's parent. If the destination term is itself below a source term, it is first moved up a level.
- **Term Control minimum**: if the taxonomy has a minimum number of terms, the posts that the merge would leave below it are listed (a post with both a source and the destination term loses one term). Choose **Do not merge** (the default) or **Merge anyway**.

The summary also has **Redirect the old addresses of the terms to the new ones**, ticked by default: see [Term Redirects](#term-redirects).

The metadata of the source terms is deleted with them.

## Terms Move

This tool moves terms from one taxonomy to another. The posts that have the terms, whatever their status, keep them in the new taxonomy. Here the demo's Genres Jazz and Bebop are moved to Categories.

1. Choose the two taxonomies and click **Choose terms**.

   ![Choose the taxonomies](../images/terms-move-1.png)

2. Tick the terms and click **Check the move**. Child terms are only moved if they are ticked too. The default term of a taxonomy cannot be moved.

   ![Choose the terms](../images/terms-move-2.png)

3. Check what will happen, and click **Move the terms**. Nothing is changed before this.

   ![Check the move](../images/terms-move-3.png)

4. The result shows the number of terms moved and merged, of posts changed, and of old addresses redirected.

   ![The result](../images/terms-move-4.png)

What happens to the terms:

- A term keeps its id, slug, description and metadata.
- If the new taxonomy already has the term (the same slug, or the same name under the same parent), the two are **merged**: the existing term is kept, and the description and metadata of the other are deleted. The check shows which terms these are.
- If both taxonomies are hierarchical, a term keeps its parent if that is moved too. Otherwise it goes to the top level, or under the nearest parent that is moved. Child terms that stay behind go up a level.
- Items of classic menus follow the terms. Blocks that refer to a term, such as a Query Loop or a Navigation link, are not changed.

The check also warns about the posts:

- **Post types that do not use the new taxonomy**: their posts would keep the terms, but WordPress would not show them. Add the post types to the taxonomy first (for an existing taxonomy, on the Post Types tab of its [Extra Functions](taxonomies.md#extra-functions-for-existing-taxonomies)).
- **Term Control limits**: the posts that would have fewer terms than the minimum of the first taxonomy, or more than the maximum of the new one, are listed. The terms are only moved if you tick **Move the terms anyway**.
- If the first taxonomy has a default term, posts left without a term get it, as when a term is deleted.

The move cannot be undone in one step, though the terms can be moved back. Terms that were merged stay merged.

## Unused Terms

This tool lists the terms of a taxonomy that no post has. Choose the taxonomy and click **Find unused terms**, tick those you do not need, click **Delete the chosen terms**, and confirm. Deleted terms cannot be restored. Here are the demo's unused Topics:

![Unused Terms](../images/unused-terms.png)

It does not use the counts shown on the terms screens, which usually cover published posts only. A term used only by a draft, or by a post in the trash, is not listed. Nor is a term with a child term that is used, or the default term of the taxonomy.

The **In a menu** column shows the terms that are in a classic menu; deleting the term removes the menu item. Blocks that refer to a term are not checked.

## Term Redirects

When a term is merged or moved, or the slug of a taxonomy is changed, the addresses of term pages change. A redirect sends visitors and search engines that use an old address to the new one, permanently (301). Page numbers and feeds are followed too.

Redirects are added by:

- **Terms Merge**, **Terms Move** and **Rename Taxonomy Slug**, unless you untick the option there;
- a change of the rewrite slug on the [Rewrite URL tab](taxonomies.md) of a taxonomy defined by the plugin.

The page lists them all. Tick those you no longer want and click **Remove the chosen redirects**. Here are the redirects from the merge and the move shown above:

![Term Redirects](../images/term-redirects.png)

A redirect is only used when nothing is found at the old address, so a new term or page with that address takes its place. If the term that a redirect leads to is later merged or moved, the redirect follows it; if that term is deleted, the redirect does nothing. With plain permalinks, terms that are merged or moved are redirected, but a change of a taxonomy's slug is not.

The redirects are not part of the Configuration Export.
