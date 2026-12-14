<?php
declare(strict_types=1);

namespace BazantikPhotoGallery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- práce s velkými soubory obrázků na disku (čtení hlaviček, zápis WebP)

/**
 * Po úspěšném zpracování nahradí nahraný originál (JPEG, HEIC) zmenšenou WebP verzí a originál smaže.
 *
 * Plán se k příloze uloží při nahrání (volby z Nastavení, případně z editoru alba), worker ho provede
 * jako poslední krok zpracování. Dokud WebP nevznikne a nejsou přepsána metadata, originál se nemaže.
 * Nahrazují se jen nově nahrané fotky; stávající fotky se nemění.
 */
class Original_Replacer {
	public const META_PLAN     = '_bazantik_orig_plan';     // „3840|gps“: největší strana a režim metadat
	public const META_REPLACED = '_bazantik_orig_replaced'; // 1 = originálem je WebP vytvořený pluginem

	public function init(): void {
		add_action( 'add_attachment', [ $this, 'remember_plan' ], 5 );
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'queue_planned' ], 10000, 2 );
	}

	/**
	 * Plán nahrazení uložený u přílohy, nebo null.
	 *
	 * @return array{px:int,meta:string}|null
	 */
	public static function plan( int $attachment_id ): ?array {
		$raw = (string) get_post_meta( $attachment_id, self::META_PLAN, true );
		if ( ! preg_match( '/^(3840|2560)\|(keep|gps|all)$/', $raw, $m ) ) {
			return null;
		}
		return [
			'px'   => (int) $m[1],
			'meta' => $m[2],
		];
	}

	public static function is_replaced( int $attachment_id ): bool {
		return '1' === (string) get_post_meta( $attachment_id, self::META_REPLACED, true );
	}

	/**
	 * Při nahrání do alba uloží k příloze plán nahrazení originálu (z Nastavení, nebo z editoru alba, pokud je volba povolena).
	 */
	public function remember_plan( int $attachment_id ): void {
		if ( ! in_array( (string) get_post_mime_type( $attachment_id ), [ 'image/jpeg', 'image/heic', 'image/heif' ], true ) ) {
			return;
		}
		$parent_id = (int) wp_get_post_parent_id( $attachment_id );
		if ( ! $parent_id || 'bazantik_album' !== get_post_type( $parent_id ) || ! Media_Optimizer::webp_supported() ) {
			return;
		}

		$mode = Settings::originals_mode();
		$px   = Settings::originals_px();
		$meta = Settings::originals_meta();

		// Volby z editoru alba: jen když to správce povolil a uživatel smí album upravovat (nonce ověřuje jádro při nahrání)
		if (
			Settings::originals_choice()
			&& wp_doing_ajax()
			&& 'upload-attachment' === sanitize_key( wp_unslash( $_POST['action'] ?? '' ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			&& isset( $_POST['bazantik_orig_mode'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			&& current_user_can( 'edit_post', $parent_id )
		) {
			$mode = 'replace' === sanitize_key( wp_unslash( $_POST['bazantik_orig_mode'] ) ) ? 'replace' : 'keep'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$px   = '2560' === sanitize_key( wp_unslash( $_POST['bazantik_orig_px'] ?? '' ) ) ? 2560 : 3840; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$sent = sanitize_key( wp_unslash( $_POST['bazantik_orig_meta'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$meta = in_array( $sent, [ 'keep', 'gps', 'all' ], true ) ? $sent : 'gps';
		}

		if ( 'replace' === $mode ) {
			update_post_meta( $attachment_id, self::META_PLAN, $px . '|' . $meta );
		}
	}

	/**
	 * Fotka s plánem nahrazení se vždy zařadí do fronty (platí i pro HEIC a pro vypnuté rychlé nahrání).
	 */
	public function queue_planned( array $metadata, int $attachment_id ): array {
		if ( null !== self::plan( $attachment_id ) && Processing_Status::PENDING !== Processing_Status::get( $attachment_id ) ) {
			Processing_Status::set( $attachment_id, Processing_Status::PENDING );
			update_post_meta( $attachment_id, Processing_Status::META_ATTEMPTS, 0 );
		}
		return $metadata;
	}

	/**
	 * Provede nahrazení originálu. Volá worker po úspěšném vytvoření všech velikostí.
	 * Při chybě vyhodí výjimku; originál se do té doby nemaže, takže fotku lze znovu zpracovat.
	 *
	 * @param array<string,mixed> $meta Metadata přílohy po zpracování.
	 * @return array<string,mixed> Nová metadata přílohy (už uložená).
	 */
	public static function replace( int $id, string $original, string $heic, array $meta, array $plan ): array {
		delete_post_meta( $id, self::META_PLAN );

		if ( ! Media_Optimizer::webp_supported() ) {
			return $meta;
		}

		$size = getimagesize( $original );
		if ( ! $size || empty( $size[0] ) || empty( $size[1] ) ) {
			throw new \RuntimeException( __( 'The image size could not be read.', 'bazantik-photo-gallery' ) );
		}
		$want    = min( (int) $plan['px'], max( (int) $size[0], (int) $size[1] ) ); // bez zvětšování
		$main    = (string) get_attached_file( $id );
		$created = false;

		// Hlavní soubor už je WebP požadované velikosti (-scaled po zpracování): jen se do něj doplní metadata
		$target = '';
		if ( ! empty( $meta['original_image'] ) && preg_match( '/\.webp$/i', $main ) && is_file( $main ) ) {
			$have = getimagesize( $main );
			if ( $have && max( (int) $have[0], (int) $have[1] ) === $want ) {
				$target = $main;
			}
		}

		try {
			if ( '' === $target ) {
				$target  = self::render_webp( $original, $want );
				$created = true;
			}
			self::apply_metadata_mode( $target, $original, $heic, (string) $plan['meta'] );

			$dim = getimagesize( $target );
			if ( ! $dim || ! filesize( $target ) ) {
				throw new \RuntimeException( __( 'The replacement file could not be verified.', 'bazantik-photo-gallery' ) );
			}
		} catch ( \Throwable $e ) {
			if ( $created && '' !== $target && is_file( $target ) ) {
				wp_delete_file( $target );
			}
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}

		// Nová metadata: hlavním souborem je WebP, původní soubor už neexistuje
		$old_main = $main;
		update_attached_file( $id, $target );
		$meta['file']     = _wp_relative_upload_path( $target );
		$meta['width']    = (int) $dim[0];
		$meta['height']   = (int) $dim[1];
		$meta['filesize'] = (int) filesize( $target );
		unset( $meta['original_image'] );
		wp_update_attachment_metadata( $id, $meta );

		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_mime_type' => 'image/webp' ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		clean_post_cache( $id );

		update_post_meta( $id, self::META_REPLACED, '1' );
		update_post_meta( $id, '_bazantik_heic_src', '0' );
		self::update_exif_data( $id, (string) $plan['meta'], (int) $dim[0], (int) $dim[1], (int) $meta['filesize'] );

		// Teprve teď je bezpečné smazat původní soubory
		$obsolete = [ $original, $heic ];
		if ( $old_main !== $target ) {
			$obsolete[] = $old_main;
		}
		$keep = [ wp_normalize_path( $target ) ];
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $info ) {
			if ( ! empty( $info['file'] ) ) {
				$keep[] = wp_normalize_path( trailingslashit( dirname( $target ) ) . wp_basename( (string) $info['file'] ) );
			}
		}
		foreach ( array_unique( array_filter( $obsolete ) ) as $path ) {
			if ( ! in_array( wp_normalize_path( $path ), $keep, true ) && self::inside_uploads( $path ) && is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		return $meta;
	}

	private static function inside_uploads( string $path ): bool {
		$uploads = wp_get_upload_dir();
		$base    = realpath( (string) $uploads['basedir'] );
		$real    = realpath( $path );
		return false !== $base && false !== $real && 0 === strpos( $real, $base . DIRECTORY_SEPARATOR );
	}

	/**
	 * Vytvoří WebP (nejdelší strana nejvýš $long_side, bez zvětšování, otočený podle EXIF orientace) vedle originálu.
	 */
	private static function render_webp( string $original, int $long_side ): string {
		wp_raise_memory_limit( 'image' );

		$dir  = trailingslashit( dirname( $original ) );
		$stem = (string) preg_replace( '/(-scaled)?\.[^.\/]+$/i', '', wp_basename( $original ) );
		$dest = $dir . $stem . '.webp';
		for ( $i = 1; is_file( $dest ); $i++ ) {
			$dest = $dir . $stem . '-' . $i . '.webp';
		}

		Media_Optimizer::set_scope( true );
		try {
			$editor = wp_get_image_editor( $original );
			if ( is_wp_error( $editor ) ) {
				throw new \RuntimeException( $editor->get_error_message() );
			}
			if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
				$rotated = $editor->maybe_exif_rotate();
				if ( is_wp_error( $rotated ) ) {
					throw new \RuntimeException( $rotated->get_error_message() );
				}
			}
			$current = $editor->get_size();
			if ( max( (int) $current['width'], (int) $current['height'] ) > $long_side ) {
				$resized = $editor->resize( $long_side, $long_side, false );
				if ( is_wp_error( $resized ) ) {
					throw new \RuntimeException( $resized->get_error_message() );
				}
			}
			$saved = $editor->save( $dest, 'image/webp' );
			unset( $editor );
			if ( is_wp_error( $saved ) ) {
				throw new \RuntimeException( $saved->get_error_message() );
			}
		} finally {
			Media_Optimizer::set_scope( false );
		}

		$path = is_array( $saved ) && ! empty( $saved['path'] ) ? (string) $saved['path'] : $dest;
		if ( ! is_file( $path ) || ! filesize( $path ) ) {
			throw new \RuntimeException( __( 'The replacement file could not be created.', 'bazantik-photo-gallery' ) );
		}
		return $path;
	}

	/**
	 * Do hotového WebP vloží EXIF z originálu podle zvoleného režimu (all = nic).
	 */
	private static function apply_metadata_mode( string $target, string $original, string $heic, string $mode ): void {
		if ( 'all' === $mode ) {
			return;
		}
		$tiff = '' !== $heic ? Download::heic_exif_tiff( $heic ) : self::jpeg_exif_tiff( $original );
		if ( strlen( $tiff ) < 16 ) {
			return;
		}
		$tiff = Download::normalize_orientation( $tiff ); // pixely jsou už otočené
		if ( 'gps' === $mode ) {
			$scrubbed = Download::scrub_exif( "Exif\0\0" . $tiff );
			if ( null === $scrubbed ) {
				return; // polohu nelze bezpečně vyčistit: raději žádný EXIF
			}
			$tiff = substr( $scrubbed, 6 );
		}
		self::write_webp_exif( $target, $tiff );
	}

	/**
	 * TIFF blok EXIF z JPEG (segment APP1). Prázdný řetězec = nenalezeno.
	 */
	private static function jpeg_exif_tiff( string $path ): string {
		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			return '';
		}
		$tiff = '';
		if ( "\xFF\xD8" === fread( $fh, 2 ) ) {
			for ( $i = 0; $i < 64; $i++ ) {
				$head = fread( $fh, 4 );
				if ( false === $head || 4 !== strlen( $head ) || "\xFF" !== $head[0] ) {
					break;
				}
				$marker = ord( $head[1] );
				if ( 0xDA === $marker || 0xD9 === $marker ) {
					break;
				}
				$len = (int) unpack( 'n', substr( $head, 2, 2 ) )[1] - 2;
				if ( $len < 0 ) {
					break;
				}
				if ( 0xE1 === $marker && $len >= 14 ) {
					$payload = (string) fread( $fh, $len );
					if ( 0 === strpos( $payload, "Exif\0\0" ) ) {
						$tiff = substr( $payload, 6 );
						break;
					}
					continue;
				}
				fseek( $fh, $len, SEEK_CUR );
			}
		}
		fclose( $fh );
		return $tiff;
	}

	/**
	 * Rozdělí soubor WebP (RIFF) na bloky [značka, data]. Null = soubor není platný WebP.
	 *
	 * @return array<int,array{0:string,1:string}>|null
	 */
	private static function webp_chunks( string $data ): ?array {
		if ( strlen( $data ) < 20 || 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
			return null;
		}
		$end    = min( strlen( $data ), 8 + (int) unpack( 'V', substr( $data, 4, 4 ) )[1] );
		$pos    = 12;
		$chunks = [];
		while ( $pos + 8 <= $end ) {
			$len = (int) unpack( 'V', substr( $data, $pos + 4, 4 ) )[1];
			if ( $pos + 8 + $len > strlen( $data ) ) {
				return null;
			}
			$chunks[] = [ substr( $data, $pos, 4 ), substr( $data, $pos + 8, $len ) ];
			$pos     += 8 + $len + ( $len & 1 );
		}
		return $chunks;
	}

	/**
	 * @param array<int,array{0:string,1:string}> $chunks
	 */
	private static function webp_build( array $chunks ): string {
		$body = 'WEBP';
		foreach ( $chunks as $chunk ) {
			$len   = strlen( $chunk[1] );
			$body .= $chunk[0] . pack( 'V', $len ) . $chunk[1] . ( 1 === ( $len & 1 ) ? "\0" : '' );
		}
		return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
	}

	/**
	 * Zapíše EXIF do souboru WebP (rozšířený formát VP8X, blok EXIF). Zápis přes dočasný soubor.
	 */
	private static function write_webp_exif( string $path, string $tiff ): void {
		$data   = (string) file_get_contents( $path );
		$chunks = self::webp_chunks( $data );
		if ( null === $chunks || array() === $chunks ) {
			throw new \RuntimeException( __( 'The replacement file is not a valid WebP image.', 'bazantik-photo-gallery' ) );
		}
		$chunks = array_values( array_filter( $chunks, static fn( array $c ): bool => 'EXIF' !== $c[0] ) );

		if ( 'VP8X' === $chunks[0][0] && strlen( $chunks[0][1] ) >= 10 ) {
			$chunks[0][1][0] = chr( ord( $chunks[0][1][0] ) | 0x08 );
		} else {
			$dim = getimagesize( $path );
			if ( ! $dim ) {
				throw new \RuntimeException( __( 'The replacement file could not be verified.', 'bazantik-photo-gallery' ) );
			}
			$le24 = static fn( int $v ): string => substr( pack( 'V', $v ), 0, 3 );
			array_unshift( $chunks, [ 'VP8X', "\x08\0\0\0" . $le24( (int) $dim[0] - 1 ) . $le24( (int) $dim[1] - 1 ) ] );
		}
		$chunks[] = [ 'EXIF', $tiff ];

		$tmp = $path . '.tmp';
		if ( false === file_put_contents( $tmp, self::webp_build( $chunks ) ) ) {
			throw new \RuntimeException( __( 'The replacement file could not be written.', 'bazantik-photo-gallery' ) );
		}
		if ( ! rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );
			throw new \RuntimeException( __( 'The replacement file could not be written.', 'bazantik-photo-gallery' ) );
		}
	}

	/**
	 * Vynuluje GPS v EXIF bloku souboru WebP (ve stejné délce). Null = nelze bezpečně vyčistit.
	 */
	public static function scrub_webp( string $data ): ?string {
		$chunks = self::webp_chunks( $data );
		if ( null === $chunks ) {
			return null;
		}
		foreach ( $chunks as $i => $chunk ) {
			if ( 'EXIF' !== $chunk[0] ) {
				continue;
			}
			$prefixed = 0 === strpos( $chunk[1], "Exif\0\0" );
			$clean    = Download::scrub_exif( $prefixed ? $chunk[1] : "Exif\0\0" . $chunk[1] );
			if ( null === $clean ) {
				return null;
			}
			$chunks[ $i ][1] = $prefixed ? $clean : substr( $clean, 6 );
		}
		return self::webp_build( $chunks );
	}

	/**
	 * Údaje o fotce zobrazované v infopanelu se upraví podle zvoleného režimu a nových rozměrů.
	 */
	private static function update_exif_data( int $id, string $mode, int $width, int $height, int $bytes ): void {
		$exif = get_post_meta( $id, '_bazantik_exif_data', true );
		if ( ! is_array( $exif ) ) {
			return;
		}
		$exif['orig_width']  = $width;
		$exif['orig_height'] = $height;
		$exif['filesize']    = size_format( $bytes );

		if ( 'gps' === $mode ) {
			unset( $exif['gps'] );
		} elseif ( 'all' === $mode ) {
			// Datum pořízení zůstává jen pro řazení alba, nikdy se nezobrazuje
			$exif = array_intersect_key(
				$exif,
				array_flip( [ 'filename', 'filesize', 'orig_width', 'orig_height', 'captured_sort' ] )
			);
		}
		update_post_meta( $id, '_bazantik_exif_data', $exif );
	}
}
