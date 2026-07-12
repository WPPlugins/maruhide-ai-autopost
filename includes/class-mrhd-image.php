<?php
/**
 * アイキャッチ自動生成（GD・M3／v0.4.6でデザイン刷新）。
 *
 * assets/font.ttf に日本語フォント(OFL)を置けばタイトルを描画。未配置なら無地フォールバック。
 * デザイン：縦グラデ背景＋左アクセントバー＋サイト名カ＋タイトル自動フィット（最大3行・天地中央）。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GDによるアイキャッチ生成。
 */
class MRHD_Image {

	const W = 1200;
	const H = 630;

	/**
	 * GDが使えるか。
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagepng' );
	}

	/**
	 * 生成してアイキャッチに設定。
	 *
	 * @param int    $post_id 投稿ID。
	 * @param string $title   タイトル。
	 * @return int アタッチメントID（失敗時0）。
	 */
	public static function generate_and_attach( $post_id, $title ) {
		if ( ! self::available() || $post_id <= 0 ) {
			return 0;
		}

		$img = imagecreatetruecolor( self::W, self::H );
		self::draw_background( $img );

		$font = MRHD_PLUGIN_DIR . 'assets/font.ttf';
		if ( file_exists( $font ) && function_exists( 'imagettftext' ) ) {
			self::draw_card( $img, $font, (string) $title );
		} elseif ( function_exists( 'imagestring' ) ) {
			// フォント未配置：ラテンのラベルのみ（assets/font.ttf 配置で日本語描画）。
			$white = imagecolorallocate( $img, 240, 245, 250 );
			imagestring( $img, 5, 84, 60, 'AI Auto Post & Recovery', $white );
		}

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['path'] ) ) {
			imagedestroy( $img );
			return 0;
		}
		$filename = 'mrhd-eyecatch-' . (int) $post_id . '.png';
		$filepath = trailingslashit( $upload['path'] ) . $filename;
		imagepng( $img, $filepath );
		imagedestroy( $img );

		$filetype   = wp_check_filetype( $filename, null );
		$attachment = array(
			'post_mime_type' => $filetype['type'],
			'post_title'     => sanitize_file_name( $filename ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);
		$attach_id = wp_insert_attachment( $attachment, $filepath, $post_id );
		if ( is_wp_error( $attach_id ) || ! $attach_id ) {
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$meta = wp_generate_attachment_metadata( $attach_id, $filepath );
		wp_update_attachment_metadata( $attach_id, $meta );
		set_post_thumbnail( $post_id, $attach_id );
		return (int) $attach_id;
	}

	/**
	 * 背景描画（縦グラデ＋下ライン）。
	 * 端の装飾はテーマのfeatured-image切り抜き(例:3/2 cover)で消えるため置かない。
	 *
	 * @param resource|GdImage $img 画像。
	 * @return void
	 */
	private static function draw_background( $img ) {
		for ( $y = 0; $y < self::H; $y++ ) {
			$t = $y / self::H;
			$c = imagecolorallocate( $img, self::lerp( 22, 12, $t ), self::lerp( 34, 26, $t ), self::lerp( 58, 24, $t ) );
			imageline( $img, 0, $y, self::W, $y, $c );
		}
		$green = imagecolorallocate( $img, 63, 185, 80 );
		imagefilledrectangle( $img, 0, self::H - 8, self::W, self::H, $green ); // 下ライン（切り抜き後も中央は残る）。
	}

	/**
	 * カード内容描画（中央寄せ・切り抜き耐性）。
	 *
	 * テーマは featured image を独自比率(Twenty Twenty-Five は 3/2)＋object-fit:cover で
	 * 表示し左右を切り抜くため、文字はすべて中央寄せ＋セーフ幅(<=900px)に収める。
	 *
	 * @param resource|GdImage $img   画像。
	 * @param string           $font  フォントパス。
	 * @param string           $title タイトル。
	 * @return void
	 */
	private static function draw_card( $img, $font, $title ) {
		$green  = imagecolorallocate( $img, 63, 185, 80 );
		$greenl = imagecolorallocate( $img, 130, 220, 160 );
		$white  = imagecolorallocate( $img, 240, 245, 250 );

		// サイト名カ（中央寄せ・上部）＋中央の短い下線。
		$site = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		if ( '' === $site ) {
			$site = 'AI Auto Post';
		}
		if ( function_exists( 'mb_substr' ) ) {
			$site = mb_substr( $site, 0, 28 );
		}
		imagettftext( $img, 24, 0, self::center_x( $font, 24, $site ), 108, $greenl, $font, $site );
		imagefilledrectangle( $img, (int) ( self::W / 2 - 42 ), 128, (int) ( self::W / 2 + 42 ), 132, $green );

		// タイトル：中央寄せ・自動フィット（最大3行・セーフ幅900）。
		$maxw     = 900;
		$maxlines = 3;
		$sizes    = array( 60, 54, 48, 42, 38, 34 );
		$size     = 34;
		$lines    = array();
		foreach ( $sizes as $s ) {
			$candidate = self::wrap( $title, $font, $s, $maxw );
			$size      = $s;
			$lines     = $candidate;
			if ( count( $candidate ) <= $maxlines ) {
				break;
			}
		}
		$lines = array_slice( $lines, 0, $maxlines );

		// タイトルブロックを本文エリア(176..H-66)の天地中央に。
		$lh          = (int) round( $size * 1.42 );
		$block_h     = count( $lines ) * $lh;
		$area_top    = 176;
		$area_bottom = self::H - 66;
		$area_h      = $area_bottom - $area_top;
		$y           = $area_top + (int) round( ( $area_h - $block_h ) / 2 ) + $size; // 1行目ベースライン。
		foreach ( $lines as $line ) {
			imagettftext( $img, $size, 0, self::center_x( $font, $size, $line ), $y, $white, $font, $line );
			$y += $lh;
		}
	}

	/**
	 * 行を横中央に置くための左端x。
	 *
	 * @param string $font フォントパス。
	 * @param int    $size サイズ。
	 * @param string $line テキスト。
	 * @return int
	 */
	private static function center_x( $font, $size, $line ) {
		$box = imagettfbbox( $size, 0, $font, $line );
		return (int) round( ( self::W - abs( $box[2] - $box[0] ) ) / 2 );
	}

	/**
	 * 色の線形補間。
	 *
	 * @param int   $a 始点。
	 * @param int   $b 終点。
	 * @param float $t 0..1。
	 * @return int
	 */
	private static function lerp( $a, $b, $t ) {
		return (int) round( $a + ( $b - $a ) * $t );
	}

	/**
	 * タイトルを画像幅で折り返し（CJK対応・1文字ずつ計測）。全行を返す。
	 *
	 * @param string $text     テキスト。
	 * @param string $font     フォントパス。
	 * @param int    $size     フォントサイズ。
	 * @param int    $maxwidth 最大幅px。
	 * @return array
	 */
	private static function wrap( $text, $font, $size, $maxwidth ) {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$lines = array();
		$cur   = '';
		foreach ( (array) $chars as $ch ) {
			$test = $cur . $ch;
			$box  = imagettfbbox( $size, 0, $font, $test );
			$w    = abs( $box[2] - $box[0] );
			if ( $w > $maxwidth && '' !== $cur ) {
				$lines[] = $cur;
				$cur     = $ch;
			} else {
				$cur = $test;
			}
		}
		if ( '' !== $cur ) {
			$lines[] = $cur;
		}
		return $lines;
	}
}
