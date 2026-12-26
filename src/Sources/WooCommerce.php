<?php
/**
 * Scan phase: WooCommerce product gallery, variation and category images (SPEC §9 component 6, F2).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Sources;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use RuntimeException;

/**
 * Reads `_product_image_gallery` (products), `_thumbnail_id` (variations) and the `thumbnail_id`
 * term meta of product categories. Only the Planner decides to run it, and only with WooCommerce active.
 * Orders are never read (SPEC §11).
 *
 * @phpstan-type Row object{meta_id:string,post_id:string,meta_key:string,meta_value:string,post_title:string,post_type:string,post_status:string,post_parent:string}
 */
final class WooCommerce {

	private const BATCH = 500;

	/*
	 * Key names, confirmed in WooCommerce 11.4.1 (downloads.wordpress.org zip, 2026-12-26):
	 * - `_product_image_gallery` on products: includes/data-stores/class-wc-product-data-store-cpt.php:503 (gallery_image_ids).
	 * - `_thumbnail_id` on variations: read as get_post_thumbnail_id() in includes/data-stores/class-wc-product-variation-data-store-cpt.php:463.
	 * - `thumbnail_id` term meta on product_cat: written in includes/admin/class-wc-admin-taxonomies.php:327, read in includes/wc-template-functions.php:3233.
	 */
	/** Postmeta rows this class reads (the SQL condition on `m` = postmeta, `p` = posts). */
	private const WHERE = "( ( m.meta_key = '_product_image_gallery' AND p.post_type = 'product' ) OR ( m.meta_key = '_thumbnail_id' AND p.post_type = 'product_variation' ) )";

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Keep the index.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store (unused: refs are returned and the Planner stores them).
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $store );
		$this->index = $index;
	}

	/**
	 * Number of gallery and variation rows to read (categories are read in the first batch).
	 */
	public function total(): int {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE " . self::WHERE ); // phpcs:ignore WordPress.DB
		$this->check_error();
		return (int) $count;
	}

	/**
	 * One batch of rows after the cursor (a `meta_id`).
	 *
	 * @param int                 $after    Last meta_id handled.
	 * @param float               $deadline microtime() after which the batch stops.
	 * @param array<string,mixed> $scan     Scan data.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $scan );
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_title, p.post_type, p.post_status, p.post_parent
				FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_id > %d AND " . self::WHERE . ' ORDER BY m.meta_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
				$after,
				self::BATCH
			)
		);
		$this->check_error();
		$rows = (array) $rows;

		$handled = array();
		$next    = $after;
		foreach ( $rows as $row ) {
			$handled[] = $row;
			$next      = (int) $row->meta_id;
			if ( $deadline < microtime( true ) ) {
				break;
			}
		}
		$refs = $this->post_refs( $handled );
		if ( 0 === $after ) {
			$refs = array_merge( $refs, $this->category_refs() );
		}

		return array(
			'next'       => $next,
			'done'       => count( $handled ),
			'finished'   => count( $rows ) === count( $handled ) && self::BATCH > count( $rows ),
			'refs'       => $refs,
			'unreadable' => array(),
		);
	}

	/**
	 * Where these files are used, by exact queries (at most 20 files).
	 *
	 * @param int[] $media_ids Media IDs.
	 * @return array{refs:array<int,array<string,mixed>>,unreadable:string[]}
	 */
	public function recheck( array $media_ids ): array {
		global $wpdb;
		$refs = array();
		foreach ( array_slice( array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) ), 0, 20 ) as $id ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_title, p.post_type, p.post_status, p.post_parent
					FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
					WHERE ( ( m.meta_key = '_product_image_gallery' AND p.post_type = 'product' AND FIND_IN_SET( %d, REPLACE( m.meta_value, ' ', '' ) ) )
					OR ( m.meta_key = '_thumbnail_id' AND p.post_type = 'product_variation' AND m.meta_value = %s ) )
					ORDER BY m.meta_id ASC",
					$id,
					(string) $id
				)
			);
			$this->check_error();
			$refs = array_merge( $refs, $this->post_refs( (array) $rows, array( $id ) ), $this->category_refs( $id ) );
		}
		return array(
			'refs'       => $refs,
			'unreadable' => array(),
		);
	}

	/**
	 * Refs for gallery and variation rows.
	 *
	 * @param object[] $rows    Rows.
	 * @param int[]    $only    Keep only these media IDs (empty: every media file).
	 * @return array<int,array<string,mixed>>
	 *
	 * @phpstan-param Row[] $rows
	 */
	private function post_refs( array $rows, array $only = array() ): array {
		$candidates = array();
		foreach ( $rows as $i => $row ) {
			$candidates[ $i ] = array_map( 'intval', array_filter( array_map( 'trim', explode( ',', (string) $row->meta_value ) ), 'ctype_digit' ) );
			if ( $only ) {
				$candidates[ $i ] = array_values( array_intersect( $candidates[ $i ], $only ) );
			}
		}
		$all   = $candidates ? array_merge( ...$candidates ) : array();
		$media = $all ? array_flip( $this->index->attachments_among( $all ) ) : array();

		$refs = array();
		foreach ( $rows as $i => $row ) {
			$variation = 'product_variation' === $row->post_type;
			$source    = $variation ? (int) $row->post_parent : (int) $row->post_id;
			$state     = Content::title_and_state( $row );
			/* translators: %s: product title */
			$label = $variation ? __( 'Image of variation “%s”', 'performant-unused-media' ) : __( 'Gallery of product “%s”', 'performant-unused-media' );
			foreach ( array_unique( $candidates[ $i ] ) as $id ) {
				if ( isset( $media[ $id ] ) && $source > 0 ) {
					$refs[ $id . '|' . $row->meta_id ] = array(
						'media_id'  => $id,
						'type'      => $variation ? 'woo_variation' : 'woo_gallery',
						'source_id' => $source,
						'label'     => sprintf( $label, $state[0] ) . $state[1],
					);
				}
			}
		}
		return array_values( $refs );
	}

	/**
	 * Refs for product category images.
	 *
	 * @param int $only One media ID, or 0 for all.
	 * @return array<int,array<string,mixed>>
	 */
	private function category_refs( int $only = 0 ): array {
		global $wpdb;
		$sql  = "SELECT t.term_id, t.name, tm.meta_value FROM {$wpdb->termmeta} tm
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'product_cat'
			JOIN {$wpdb->terms} t ON t.term_id = tm.term_id
			WHERE tm.meta_key = 'thumbnail_id'";
		$sql  = $only ? $wpdb->prepare( $sql . ' AND tm.meta_value = %s ORDER BY tm.meta_id', (string) $only ) : $sql . ' ORDER BY tm.meta_id'; // phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB
		$this->check_error();
		$ids = array();
		foreach ( (array) $rows as $row ) {
			$ids[] = (int) $row->meta_value;
		}
		$media = $ids ? array_flip( $this->index->attachments_among( $ids ) ) : array();

		$refs = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $media[ (int) $row->meta_value ] ) ) {
				$refs[] = array(
					'media_id'  => (int) $row->meta_value,
					'type'      => 'woo_category',
					'source_id' => (int) $row->term_id,
					/* translators: %s: product category name */
					'label'     => sprintf( __( 'Image of product category “%s”', 'performant-unused-media' ), $row->name ),
				);
			}
		}
		return $refs;
	}

	/**
	 * Throw the database's error, so the job runner can report the cause.
	 *
	 * @throws RuntimeException When the last query failed.
	 */
	private function check_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
