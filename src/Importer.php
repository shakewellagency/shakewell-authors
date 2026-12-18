<?php
/**
 * Reads Co-Authors Plus data straight from the database and writes this plugin's author lists.
 *
 * Co-Authors Plus stores a post's authors as terms of the taxonomy "author" (term_order is the author
 * order). A term's name is the author's login and its slug is "cap-" plus the nicename. A guest author is
 * a post of type "guest-author" whose post_name equals that term slug, with "cap-*" post meta. A term with
 * no guest author belongs to a WordPress user. Reading with SQL means this works with Co-Authors Plus
 * deactivated and its taxonomy unregistered.
 *
 * @package Shakewell\Authors
 */

namespace Shakewell\Authors;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- One-off migration over a taxonomy that may not be registered; results are read once.

/**
 * Import and verify. Methods return plain arrays so the CLI only has to print them.
 */
final class Importer {

	private const GUEST    = 'guest-author';
	private const TAXONOMY = 'author';
	private const SRC_META = '_shakewell_authors_source';

	/**
	 * Resolved authors by term slug.
	 *
	 * @var array<string,array|null>
	 */
	private array $cache = array();

	/**
	 * Posts per batch.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Creates an importer.
	 *
	 * @param int $batch Posts per batch.
	 */
	public function __construct( int $batch = 200 ) {
		$this->batch = max( 1, $batch );
	}

	/**
	 * Yields batches of post id => ordered list of author terms (slug, name).
	 *
	 * @return \Generator<int,array<int,array<int,array{slug:string,name:string}>>>
	 */
	private function batches(): \Generator {
		global $wpdb;
		$after = 0;
		while ( true ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr
					JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
					JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type <> 'revision' AND p.post_status <> 'auto-draft'
					WHERE tr.object_id > %d ORDER BY tr.object_id LIMIT %d",
					self::TAXONOMY,
					$after,
					$this->batch
				)
			);
			if ( ! $ids ) {
				return;
			}
			// Only the batch's own ids: a revision or auto-draft inside the id range must not be read.
			$in    = implode( ',', array_map( 'intval', $ids ) );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT tr.object_id, t.slug, t.name FROM {$wpdb->term_relationships} tr
					JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
					JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
					WHERE tr.object_id IN ( {$in} ) ORDER BY tr.object_id, tr.term_order, t.term_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
					self::TAXONOMY
				)
			);
			$batch = array();
			foreach ( $rows as $row ) {
				$batch[ (int) $row->object_id ][] = array(
					'slug' => $row->slug,
					'name' => $row->name,
				);
			}
			yield $batch;
			$after = (int) end( $ids );
		}
	}

	/**
	 * Works out who an author term stands for.
	 *
	 * @param string $slug Term slug.
	 * @param string $name Term name (the author's login).
	 * @return array{kind:string,display_name:string,user_id?:int,guest_id?:int,bio?:string,thumb?:int}|null Null when unresolvable.
	 */
	private function resolve( string $slug, string $name ): ?array {
		if ( array_key_exists( $slug, $this->cache ) ) {
			return $this->cache[ $slug ];
		}
		global $wpdb;
		$found = null;
		$guest = $wpdb->get_var(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND post_status <> 'trash' ORDER BY ID LIMIT 1", self::GUEST, $slug )
		);
		if ( $guest ) {
			$found = $this->guest( (int) $guest, $slug );
		} else {
			$nicename = 0 === strpos( $slug, 'cap-' ) ? substr( $slug, 4 ) : $slug;
			$user     = get_user_by( 'slug', $nicename );
			$user     = $user ? $user : get_user_by( 'slug', $slug );
			$user     = $user ? $user : get_user_by( 'login', $name );
			if ( $user ) {
				// Co-Authors Plus shows a user's linked guest author in place of the user.
				$linked = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT p.ID, p.post_name FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'cap-linked_account' AND m.meta_value = %s
						WHERE p.post_type = %s AND p.post_status <> 'trash' ORDER BY p.ID LIMIT 1",
						$user->user_login,
						self::GUEST
					)
				);
				$found  = $linked
					? $this->guest( (int) $linked->ID, $linked->post_name )
					: array(
						'kind'         => 'user',
						'user_id'      => $user->ID,
						'display_name' => $user->display_name,
					);
			}
		}
		$this->cache[ $slug ] = $found;
		return $found;
	}

	/**
	 * Builds the author for a guest author post. One mapped to a user of the same name is that user.
	 *
	 * @param int    $guest_id Guest author post id.
	 * @param string $slug     The guest author's post name.
	 * @return array
	 */
	private function guest( int $guest_id, string $slug ): array {
		$display = (string) get_post_meta( $guest_id, 'cap-display_name', true );
		$found   = array(
			'kind'         => 'guest',
			'slug'         => $slug,
			'display_name' => '' !== $display ? $display : get_the_title( $guest_id ),
			'bio'          => (string) get_post_meta( $guest_id, 'cap-description', true ),
			'thumb'        => (int) get_post_meta( $guest_id, '_thumbnail_id', true ),
		);
		$login   = (string) get_post_meta( $guest_id, 'cap-linked_account', true );
		$linked  = '' !== $login ? get_user_by( 'login', $login ) : false;
		if ( $linked && $linked->display_name === $found['display_name'] ) {
			return array(
				'kind'         => 'user',
				'user_id'      => $linked->ID,
				'display_name' => $linked->display_name,
			);
		}
		return $found;
	}

	/**
	 * Finds or creates the profile for a guest author, keyed by its Co-Authors Plus post name.
	 *
	 * @param string $slug  Term slug (the guest author's post_name).
	 * @param array  $guest Resolved guest author.
	 * @param bool   $dry   When true nothing is written and 0 is returned for a missing profile.
	 * @param bool   $made  Set to true when a profile was (or would be) created.
	 */
	private function profile_id( string $slug, array $guest, bool $dry, bool &$made ): int {
		$existing = get_posts(
			array(
				'post_type'      => Authors::PROFILE,
				'post_status'    => 'any',
				'meta_key'       => self::SRC_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( $existing ) {
			return (int) $existing[0];
		}
		$made = true;
		if ( $dry ) {
			return 0;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => Authors::PROFILE,
				'post_status'  => 'publish',
				'post_title'   => wp_slash( $guest['display_name'] ),
				'post_excerpt' => wp_slash( $guest['bio'] ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, self::SRC_META, wp_slash( $slug ) );
		if ( $guest['thumb'] && 'attachment' === get_post_type( $guest['thumb'] ) ) {
			set_post_thumbnail( $id, $guest['thumb'] );
		}
		return (int) $id;
	}

	/**
	 * Writes the ordered author list on every post that has Co-Authors Plus terms.
	 *
	 * @param bool $dry Report what would change without writing.
	 * @return array<string,int>
	 */
	public function import( bool $dry = false ): array {
		$n             = array_fill_keys( array( 'posts', 'updated', 'unchanged', 'profiles_created', 'unresolved_terms' ), 0 );
		$seen_profiles = array();
		foreach ( $this->batches() as $batch ) {
			foreach ( $batch as $post_id => $terms ) {
				++$n['posts'];
				$refs = array();
				foreach ( $terms as $term ) {
					$who = $this->resolve( $term['slug'], $term['name'] );
					if ( ! $who ) {
						++$n['unresolved_terms'];
						continue;
					}
					if ( 'user' === $who['kind'] ) {
						$refs[] = 'user:' . $who['user_id'];
						continue;
					}
					$made = false;
					$pid  = $this->profile_id( $who['slug'], $who, $dry, $made );
					if ( $made && ! isset( $seen_profiles[ $who['slug'] ] ) ) {
						++$n['profiles_created'];
					}
					$seen_profiles[ $who['slug'] ] = true;
					if ( 0 === $pid && ! $dry ) {
						++$n['unresolved_terms'];
						continue;
					}
					// A profile a dry run would create has no id yet; 0 never equals a stored reference.
					$refs[] = 'profile:' . $pid;
				}
				// A user term and the user's linked guest author can both point at the same profile.
				$refs = array_values( array_unique( $refs ) );
				if ( ! $refs || get_post_meta( $post_id, Authors::META, true ) === $refs ) {
					++$n['unchanged'];
					continue;
				}
				++$n['updated'];
				if ( ! $dry ) {
					update_post_meta( $post_id, Authors::META, $refs );
				}
			}
		}
		return $n;
	}

	/**
	 * Author names in order for every post with Co-Authors Plus terms, as Co-Authors Plus itself reports them.
	 * Run while Co-Authors Plus is active; verify() compares against it later.
	 *
	 * @param callable $get Returns a post's author objects; Co-Authors Plus's get_coauthors().
	 * @return array<int,string[]> Post id => names.
	 */
	public function snapshot( ?callable $get = null ): array {
		$get = $get ?? 'get_coauthors';
		$out = array();
		foreach ( $this->batches() as $batch ) {
			foreach ( array_keys( $batch ) as $post_id ) {
				$out[ $post_id ] = array_values( wp_list_pluck( $get( $post_id ), 'display_name' ) );
			}
		}
		return $out;
	}

	/**
	 * Compares each snapshot post's author names, in order, with this plugin's.
	 *
	 * @param array<int,string[]> $snapshot From snapshot().
	 * @return array{checked:int,differences:array<int,array{post_id:int,expected:string[],actual:string[]}>}
	 */
	public function verify( array $snapshot ): array {
		$out = array(
			'checked'     => 0,
			'differences' => array(),
		);
		foreach ( $snapshot as $post_id => $expected ) {
			++$out['checked'];
			$actual = wp_list_pluck( Authors::get( (int) $post_id ), 'display_name' );
			if ( array_values( $expected ) !== $actual ) {
				$out['differences'][] = array(
					'post_id'  => (int) $post_id,
					'expected' => $expected,
					'actual'   => $actual,
				);
			}
		}
		return $out;
	}
}
