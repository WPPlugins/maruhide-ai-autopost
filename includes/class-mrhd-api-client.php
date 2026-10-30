<?php
/**
 * 生成APIクライアント（BYOK：Anthropic / OpenAI、または WordPress AI Client）。M1。
 *
 * 応答は1〜2分かかりうるため、必ず非同期ジョブ内から呼ぶこと（timeoutを長めに設定）。
 * 出力上限で途中終了した応答は「失敗」として扱い、途中で切れた記事を保存しない。
 *
 * @package Maruhide_AI_AutoPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI生成APIクライアント。
 */
class MRHD_API_Client {

	/** リクエストタイムアウト秒（思考を伴うモデルは長い）。 */
	const TIMEOUT = 300;

	/**
	 * 最大トークン（思考＋本文の合計に効く）。
	 * 実測（2026-10-30）：日本語2000字超の記事で出力は約2,700〜5,400トークン。4096では新世代モデルが途中終了した。
	 */
	const MAX_TOKENS = 16000;

	/**
	 * プロバイダに応じて生成。
	 *
	 * @param string $provider anthropic|openai|wp_ai。
	 * @param string $api_key  BYOKキー（wp_ai では未使用）。
	 * @param string $model    モデル名（wp_ai では未使用）。
	 * @param string $prompt   プロンプト。
	 * @return array|WP_Error {title, content} または WP_Error（data['retry']=false はリトライ不要）。
	 */
	public function generate( $provider, $api_key, $model, $prompt ) {
		if ( 'wp_ai' === $provider ) {
			return $this->generate_wp_ai( $prompt );
		}
		$model = trim( (string) $model );
		if ( 'openai' === $provider ) {
			if ( '' === $model || 0 === strpos( $model, 'claude' ) ) {
				return $this->fatal( 'mrhd_model', __( 'OpenAI のモデル名を設定画面で入力してください（Claude のモデル名のままになっています）。', 'maruhide-ai-autopost' ) );
			}
			return $this->generate_openai( $api_key, $model, $prompt );
		}
		if ( '' === $model || 0 !== strpos( $model, 'claude' ) ) {
			return $this->fatal( 'mrhd_model', __( 'Anthropic（Claude）のモデル名を設定画面で入力してください。', 'maruhide-ai-autopost' ) );
		}
		return $this->generate_anthropic( $api_key, $model, $prompt );
	}

	/**
	 * Anthropic Messages API。
	 *
	 * @param string $api_key キー。
	 * @param string $model   モデル。
	 * @param string $prompt  プロンプト。
	 * @return array|WP_Error
	 */
	private function generate_anthropic( $api_key, $model, $prompt ) {
		$resp = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'x-api-key'         => $api_key,
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => $model,
						'max_tokens' => self::MAX_TOKENS,
						'messages'   => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
					)
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
			return $this->http_error( 'Anthropic', $code, $msg );
		}
		if ( isset( $body['stop_reason'] ) && 'max_tokens' === $body['stop_reason'] ) {
			return $this->truncated( 'Anthropic' );
		}
		// 思考（thinking）ブロックが先頭に来るモデルがあるため、text ブロックだけを連結する。
		$text = '';
		if ( isset( $body['content'] ) && is_array( $body['content'] ) ) {
			foreach ( $body['content'] as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text .= $block['text'];
				}
			}
		}
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'mrhd_api', 'Anthropic: empty response' );
		}
		return $this->split_title_body( $text );
	}

	/**
	 * OpenAI Chat Completions API。
	 *
	 * @param string $api_key キー。
	 * @param string $model   モデル。
	 * @param string $prompt  プロンプト。
	 * @return array|WP_Error
	 */
	private function generate_openai( $api_key, $model, $prompt ) {
		$resp = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'content-type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'                 => $model,
						'messages'              => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
						// 推論系モデルは max_tokens を受け付けないため max_completion_tokens を使う。
						'max_completion_tokens' => self::MAX_TOKENS,
					)
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
			return $this->http_error( 'OpenAI', $code, $msg );
		}
		if ( isset( $body['choices'][0]['finish_reason'] ) && 'length' === $body['choices'][0]['finish_reason'] ) {
			return $this->truncated( 'OpenAI' );
		}
		$text = isset( $body['choices'][0]['message']['content'] ) ? $body['choices'][0]['message']['content'] : '';
		if ( '' === trim( (string) $text ) ) {
			return new WP_Error( 'mrhd_api', 'OpenAI: empty response' );
		}
		return $this->split_title_body( $text );
	}

	/**
	 * WordPress AI Client（WordPress 7.0+、設定 > コネクタ で登録したプロバイダ）。
	 *
	 * @param string $prompt プロンプト。
	 * @return array|WP_Error
	 */
	private function generate_wp_ai( $prompt ) {
		if ( ! self::wp_ai_available() ) {
			return $this->fatal( 'mrhd_wp_ai', __( 'WordPress AI を利用できません（WordPress 7.0 以降と、AIプロバイダの接続が必要です）。', 'maruhide-ai-autopost' ) );
		}

		$timeout = static function () {
			return (float) self::TIMEOUT;
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		// WordPress 7.0 未満では関数が存在しないため、存在確認（wp_ai_available）の後に動的に呼ぶ。
		$builder = call_user_func( 'wp_ai_client_prompt', $prompt )->using_max_tokens( self::MAX_TOKENS );
		remove_filter( 'wp_ai_client_default_request_timeout', $timeout );

		if ( ! $builder->is_supported_for_text_generation() ) {
			return $this->fatal( 'mrhd_wp_ai', __( 'WordPress AI にテキスト生成に対応したプロバイダが接続されていません（設定 > コネクタ をご確認ください）。', 'maruhide-ai-autopost' ) );
		}

		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		try {
			$candidates = $result->getCandidates();
			if ( ! empty( $candidates ) && $candidates[0]->getFinishReason()->isLength() ) {
				return $this->truncated( 'WordPress AI' );
			}
			$text = $result->toText();
		} catch ( Exception $e ) {
			return new WP_Error( 'mrhd_api', 'WordPress AI: ' . $e->getMessage() );
		}

		if ( '' === trim( (string) $text ) ) {
			return new WP_Error( 'mrhd_api', 'WordPress AI: empty response' );
		}
		return $this->split_title_body( $text );
	}

	/**
	 * WordPress AI Client が使える環境か（WordPress 7.0+）。
	 *
	 * @return bool
	 */
	public static function wp_ai_available() {
		return function_exists( 'wp_ai_client_prompt' ) && ( ! function_exists( 'wp_supports_ai' ) || call_user_func( 'wp_supports_ai' ) );
	}

	/**
	 * HTTPエラーを WP_Error に変換（認証・モデル名の誤りはリトライしない）。
	 *
	 * @param string $vendor プロバイダ名。
	 * @param int    $code   HTTPステータス。
	 * @param string $msg    APIのエラーメッセージ。
	 * @return WP_Error
	 */
	private function http_error( $vendor, $code, $msg ) {
		if ( 401 === $code || 403 === $code ) {
			/* translators: 1: provider name, 2: API error message */
			return $this->fatal( 'mrhd_auth', sprintf( __( '%1$s: APIキーが通りません。キーと課金設定をご確認ください（%2$s）', 'maruhide-ai-autopost' ), $vendor, $msg ) );
		}
		if ( 404 === $code ) {
			/* translators: 1: provider name, 2: API error message */
			return $this->fatal( 'mrhd_model', sprintf( __( '%1$s: モデル名が見つかりません。設定画面のモデル名をご確認ください（%2$s）', 'maruhide-ai-autopost' ), $vendor, $msg ) );
		}
		return new WP_Error( 'mrhd_api', $vendor . ': ' . $msg );
	}

	/**
	 * 出力上限で途中終了した応答のエラー（同じ条件で再試行しても切れるためリトライしない）。
	 *
	 * @param string $vendor プロバイダ名。
	 * @return WP_Error
	 */
	private function truncated( $vendor ) {
		/* translators: %s: provider name */
		return $this->fatal( 'mrhd_truncated', sprintf( __( '%s: 出力上限に達し記事が途中で終わったため、保存しませんでした。', 'maruhide-ai-autopost' ), $vendor ) );
	}

	/**
	 * リトライ不要のエラーを作る。
	 *
	 * @param string $code    エラーコード。
	 * @param string $message メッセージ。
	 * @return WP_Error
	 */
	private function fatal( $code, $message ) {
		return new WP_Error( $code, $message, array( 'retry' => false ) );
	}

	/**
	 * 応答テキストを「1行目=タイトル / 残り=本文」に分割。
	 *
	 * @param string $text 応答テキスト。
	 * @return array {title, content}
	 */
	private function split_title_body( $text ) {
		$text  = trim( $text );
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$title = trim( (string) array_shift( $lines ) );
		$title = preg_replace( '/^#+\s*/', '', $title );      // 先頭のMarkdown見出し記号を除去
		$title = trim( wp_strip_all_tags( $title ), " \t\"'" );
		$body  = trim( implode( "\n", $lines ) );
		return array(
			'title'   => $title,
			'content' => $body,
		);
	}
}
