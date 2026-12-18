=== Shakewell Multiple Authors ===
Contributors: shakewellagency
Tags: authors, multiple authors, byline, co-authors, guest authors
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give a post more than one author, in order, using users or private author profiles. Imports from Co-Authors Plus.

== Description ==

Editors get an "Authors" box on the post edit screen. Pick WordPress users or author profiles and put them in order: drag them, or use the Up and Down buttons, which work with a keyboard and screen readers. Themes read the list with two template functions.

What it does:

* An Authors box on posts (other post types through a filter).
* Author profiles for people who have no login: a display name, an optional photo and a short bio.
* The ordered list is stored in one post meta field. The post's normal author is never changed.
* A WP-CLI import from Co-Authors Plus, and a command that checks the result.

What it deliberately does not do: it creates no author archive pages, adds no REST routes, changes no queries, and does not edit `post_author`. Author profiles are private: they have no public URL, are not in search and are not in the REST API.

= Usage =

Edit a post, find the Authors box, type a name in "Add an author" and choose a match. Use Up, Down and Remove to arrange the list, or drag the rows. Update the post. With no authors listed, the post author is used.

To use the box on other post types, add this to a plugin or theme:

`add_filter( 'shakewell_authors_post_types', fn( $types ) => array( 'post', 'page' ) );`

= Template functions =

`shakewell_get_authors( $post = null )` returns the ordered authors as arrays with `type` (`user` or `profile`), `id` and `display_name`. It falls back to the post's author when none are set.

`shakewell_authors_names( $post = null )` returns the names as a readable list, such as "Ann, Bo, and Cy".

Both return plain text. Escape it when you print it:

`<?php echo esc_html( shakewell_authors_names() ); ?>`

= Edit rights for listed authors =

Off by default. Co-Authors Plus lets every co-author edit and delete the posts they are listed on, even when someone else wrote the post. To keep that when switching, add `add_filter( 'shakewell_authors_edit_rights', '__return_true' );`.

A listed author is then treated like the post's own author, for the post types that have the Authors box. Core's "edit others" and "delete others" capabilities are swapped for the plain "edit" and "delete" ones, and the status capabilities stay, so the user's role still decides: an author role can edit a published post it is listed on, a contributor cannot. Saving from the classic editor is allowed for the post whose save nonce core has just checked, and only when the post author field is unchanged.

A listed author cannot change the list. With edit rights on, changing authors needs the post type's "edit others" capability on the user's own role, so nobody can hand out access to the posts they were given. That includes an author-role user on a post they wrote; a site can relax it with the `shakewell_authors_can_set` filter. A user who cannot change the list sees it read-only.

= Importing from Co-Authors Plus =

The import reads Co-Authors Plus data straight from the database, so it works even after Co-Authors Plus is deactivated. It never changes Co-Authors Plus data or `post_author`.

1. Take a database backup.
2. While Co-Authors Plus is still active, run `wp shakewell-authors export-snapshot snapshot.json`. It saves each post's author names as Co-Authors Plus itself reports them.
3. Run `wp shakewell-authors import-coauthors --dry-run` and read the counts.
4. Run `wp shakewell-authors import-coauthors`. Guest authors become author profiles, authors that are WordPress users are referenced directly, and every post gets its list in the same order. A guest author mapped to a user is treated as that user when both have the same display name, otherwise it keeps its own profile so the name does not change.
5. Run `wp shakewell-authors verify snapshot.json`. It compares every post's author names, in order, with the snapshot and lists any difference.
6. Change your theme to call `shakewell_get_authors()` instead of `get_coauthors()`, then deactivate Co-Authors Plus.

The import can be run again: profiles are reused and each post's list is rewritten from Co-Authors Plus, so run it before editors start using this plugin's box. `--batch=<n>` sets how many posts are read per query.

= Privacy =

The plugin stores author names, bios and photos that editors enter, and sends nothing anywhere. Author profiles are not public and not in the REST API. Your theme decides what to show; showing an author's name on a page is a decision about your visitors' view of your staff and guests, so only show what the person agreed to.

Deleting the plugin keeps its data. To remove the author lists and profiles on deletion, define `SHAKEWELL_AUTHORS_DELETE_DATA` as `true` in wp-config.php before deleting.

= External services =

None. The plugin makes no outside requests.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it with Composer.
2. Activate it from the Plugins screen.

== Frequently Asked Questions ==

= Does it show authors on my site? =

No. It stores them and gives your theme the template functions. It adds no archives or markup.

= Does it change the post author? =

No. The post author is only used when a post has no authors listed.

= Can an author profile be viewed or fetched by the public? =

No. Profiles are private and have no REST route.

= Do the authors appear in the REST API? =

No. The author list is not exposed there.

= Where do I report a security problem? =

Please do not open a public issue. Follow SECURITY.md in the plugin's repository.

== Changelog ==

= 0.2.1 =
* Import follows Co-Authors Plus for a user who has a linked guest author: the guest author is kept, as Co-Authors Plus shows it.
* verify now compares against a snapshot taken from Co-Authors Plus itself (new export-snapshot command), not against the import's own logic.
* Import no longer reads author terms of revisions that sit between two posts.

= 0.2.0 =
* Optional edit rights for listed authors, matching Co-Authors Plus, off by default. With it on, only users with the post type's edit others capability can change the author list.

= 0.1.1 =
* Site-neutral release: metadata and documentation tidy-up, checked against the plugin directory guidelines. No change in behaviour.

= 0.1.0 =
* First release: Authors box, private author profiles, template functions, Co-Authors Plus import and verify commands.
