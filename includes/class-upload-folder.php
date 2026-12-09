<?php
declare(strict_types=1);

namespace BazantikPhotoGallery;

defined( 'ABSPATH' ) || exit;

/**
 * Soubory nahrané do alba se ukládají do vlastní složky uvnitř uploads (uploads/bazantik-photo-gallery/…),
 * aby nebyly promíchané s ostatními uploady webu. Dál se třídí podle roku a měsíce stejně jako jádro
 * (respektuje volbu „Organize my uploads into month- and year-based folders“). Existující soubory se nepřesouvají.
 */
class Upload_Folder {
	public const DIR = 'bazantik-photo-gallery';

	/** Platí jen pro právě probíhající nahrávání souboru do alba (jeden požadavek = jeden soubor). */
	private static bool $active = false;

	public function init(): void {
		add_filter( 'wp_handle_upload_prefilter', [ $this, 'maybe_flag_upload' ], 9 );
		add_filter( 'wp_handle_upload', [ $this, 'unflag_upload' ] );
		add_filter( 'upload_dir', [ $this, 'filter_upload_dir' ] );
	}

	/**
	 * Název složky (relativně k uploads) nebo prázdný řetězec, když je funkce vypnutá.
	 */
	public static function folder(): string {
		if ( ! Settings::upload_folder() ) {
			return '';
		}

		$folder = apply_filters( 'bazantik_upload_folder', self::DIR );
		$folder = is_string( $folder ) ? trim( $folder, '/' ) : '';

		// Jen bezpečné názvy (žádné „..“, lomítka na začátku ani speciální znaky)
		return preg_match( '#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $folder ) ? $folder : '';
	}

	/**
	 * Zapne přesměrování pro nahrávání souboru do alba. Soubor sám nemění.
	 */
	public function maybe_flag_upload( array $file ): array {
		self::$active = false;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce ověřuje samotné nahrávání v jádru WordPressu
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( $_REQUEST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- jen čtení ID rodiče, nic se neukládá

		if ( $post_id && 'bazantik_album' === get_post_type( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
			self::$active = true;
		}

		return $file;
	}

	public function unflag_upload( $upload ) {
		self::$active = false;
		return $upload;
	}

	/**
	 * Zapne přesměrování pro vlastní zápis souboru pluginu (např. náhled videa přes wp_upload_bits()).
	 */
	public static function activate(): void {
		self::$active = true;
	}

	public static function deactivate(): void {
		self::$active = false;
	}

	/**
	 * Předřadí složku pluginu před podsložku jádra (rok/měsíc).
	 *
	 * @param array<string, mixed> $dirs
	 * @return array<string, mixed>
	 */
	public function filter_upload_dir( $dirs ) {
		if ( ! self::$active || ! is_array( $dirs ) || ! empty( $dirs['error'] ) ) {
			return $dirs;
		}

		$folder = self::folder();
		if ( '' === $folder ) {
			return $dirs;
		}

		$prefix = '/' . $folder;
		$subdir = (string) ( $dirs['subdir'] ?? '' );
		if ( $subdir === $prefix || 0 === strpos( $subdir, $prefix . '/' ) ) {
			return $dirs;
		}

		$dirs['subdir'] = $prefix . $subdir;
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];

		return $dirs;
	}
}
