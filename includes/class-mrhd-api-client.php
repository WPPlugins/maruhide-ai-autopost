<?php
/**
 * 生成APIクライアント（BYOK：Anthropic / OpenAI）。M1。
 *
 * 応答は1〜2分かかりうるため、必ず非同期ジョブ内から呼ぶこと（timeoutを長めに設定）。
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

	/** リクエストタイムアウト秒（生成は長い）。 */
	const TIMEOUT = 120;

	/** 最大トークン。 */
	const MAX_TOKENS = 4096;

	/**
	 * プロバイダに応じて生成。
	 *
	 * @param string $provider anthropic|openai。
	 * @param string $api_key  BYOKキー。
	 * @param string $model    モデル名。
	 * @param string $prompt   プロンプト。
	 * @return array|WP_Error {title, content} または WP_Error。
	 */
	public function generate( $provider, $api_key, $model, $prompt ) {
		if ( 'openai' === $provider ) {
			return $this->generate_openai( $api_key, $model, $prompt );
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
			return new WP_Error( 'mrhd_api', 'Anthropic: ' . $msg );
		}
		$text = isset( $body['content'][0]['text'] ) ? $body['content'][0]['text'] : '';
		if ( '' === trim( (string) $text ) ) {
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
						'model'      => $model,
						'messages'   => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
						'max_tokens' => self::MAX_TOKENS,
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
			return new WP_Error( 'mrhd_api', 'OpenAI: ' . $msg );
		}
		$text = isset( $body['choices'][0]['message']['content'] ) ? $body['choices'][0]['message']['content'] : '';
		if ( '' === trim( (string) $text ) ) {
			return new WP_Error( 'mrhd_api', 'OpenAI: empty response' );
		}
		return $this->split_title_body( $text );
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
