<?php
/**
 * An uploads folder with 100,000 unowned files in 50 year/month folders, plus attachments whose files must not be listed (SPEC §10, F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the fixture writes plain files under a private uploads folder.

/**
 * Creates the files in a folder given as the uploads base directory; the caller points uploads at it.
 */
final class LargeUploads {

	/** Year/month folders the files are spread over. */
	public const FOLDERS = 50;

	/** Attachments whose files sit among the unowned ones. */
	public const ATTACHMENTS = 100;

	/**
	 * Attachment files relative to uploads, in creation order.
	 *
	 * @var string[]
	 */
	public array $attachment_files = array();

	/**
	 * Set the size.
	 *
	 * @param string $base  Uploads base directory (an existing, empty folder).
	 * @param int    $files Unowned files in all folders together.
	 */
	public function __construct( private string $base, private int $files = 100000 ) {}

	/**
	 * Create the folders and files.
	 */
	public function build(): void {
		$per_folder = intdiv( $this->files, self::FOLDERS );
		for ( $f = 0; $f < self::FOLDERS; $f++ ) {
			$folder = $this->folder( $f );
			wp_mkdir_p( $this->base . '/' . $folder );
			for ( $i = 0; $i < $per_folder; $i++ ) {
				touch( $this->base . '/' . $folder . "/stray-$i.jpg" );
			}
		}
		for ( $a = 0; $a < self::ATTACHMENTS; $a++ ) {
			$rel = $this->folder( $a % self::FOLDERS ) . "/att-$a.jpg";
			touch( $this->base . '/' . $rel );
			$this->attachment_files[] = $rel;
		}
	}

	/**
	 * Expected number of unowned files.
	 */
	public function unowned(): int {
		return intdiv( $this->files, self::FOLDERS ) * self::FOLDERS;
	}

	/**
	 * Year/month folder number $n (0-based): 2001/01 to 2005/10.
	 *
	 * @param int $n Folder number.
	 */
	public function folder( int $n ): string {
		return sprintf( '%04d/%02d', 2001 + intdiv( $n, 10 ), 1 + $n % 10 );
	}

	/**
	 * Remove everything under the base directory.
	 */
	public function clean(): void {
		$this->rm( $this->base );
	}

	/**
	 * Remove a path and everything below it.
	 *
	 * @param string $path Path.
	 */
	private function rm( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
			$this->rm( $path . '/' . $name );
		}
		rmdir( $path );
	}
}
