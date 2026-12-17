<?php
defined( 'ABSPATH' ) || exit;

/**
 * Encrypt and store the checkout account password in the WooCommerce session.
 *
 * Loaded on demand from FluidCheckout_Steps. No singleton bootstrap.
 */
class FluidCheckout_Checkout_Account_Password_Store {

	/**
	 * Session key without the Fluid Checkout session prefix.
	 */
	const SESSION_KEY = 'checkout_account_password_encrypted';

	/**
	 * Payload format version.
	 */
	const PAYLOAD_VERSION = 1;

	/**
	 * AES-256-GCM IV length in bytes.
	 */
	const IV_LENGTH = 12;

	/**
	 * AES-256-GCM auth tag length in bytes.
	 */
	const TAG_LENGTH = 16;



	/**
	 * Whether encrypted account password persistence is enabled.
	 */
	public function is_persistence_enabled() {
		/**
		 * Filters whether the checkout account password is stored encrypted in the session.
		 *
		 * @since 5.1.1
		 *
		 * @param bool $enabled Whether persistence is enabled. Default true.
		 */
		return (bool) apply_filters( 'fc_checkout_persist_encrypted_account_password', true );
	}

	/**
	 * Whether OpenSSL AES-256-GCM is available for encrypt and decrypt.
	 */
	public function is_openssl_available() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	/**
	 * Get the encryption key derived from WordPress auth salts.
	 */
	public function get_encryption_key() {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}

	/**
	 * Get the full WooCommerce session key for the encrypted password payload.
	 */
	public function get_session_storage_key() {
		return FluidCheckout::SESSION_PREFIX . self::SESSION_KEY;
	}



	/**
	 * Encrypt a plaintext password for session storage.
	 *
	 * @param   string  $plaintext  The password to encrypt.
	 *
	 * @return  array|WP_Error  Payload array on success, WP_Error on failure.
	 */
	public function encrypt_password( $plaintext ) {
		// Bail if OpenSSL is not available
		if ( ! $this->is_openssl_available() ) { return new WP_Error( 'fc_openssl_unavailable', 'OpenSSL AES-256-GCM is not available.' ); }

		// Encrypt password with a unique IV, which is also needed to decrypt it
		$iv = random_bytes( self::IV_LENGTH );
		$tag = '';
		$cipher = openssl_encrypt(
			(string) $plaintext,
			'aes-256-gcm',
			$this->get_encryption_key(),
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			'',
			self::TAG_LENGTH
		);

		// Bail if encryption failed
		if ( false === $cipher || '' === $tag ) { return new WP_Error( 'fc_encrypt_failed', 'Unable to encrypt the account password.' ); }

		return array(
			'v'            => self::PAYLOAD_VERSION,
			'iv'           => base64_encode( $iv ),
			'tag'          => base64_encode( $tag ),
			'cipher'       => base64_encode( $cipher ),
		);
	}

	/**
	 * Decrypt a session password payload.
	 *
	 * @param   array  $payload  Encrypted payload from the session.
	 *
	 * @return  string|false  Plaintext password, or false on failure.
	 */
	public function decrypt_password( $payload ) {
		// Bail if payload is invalid
		if ( ! is_array( $payload ) || ! isset( $payload[ 'v' ], $payload[ 'iv' ], $payload[ 'tag' ], $payload[ 'cipher' ] ) ) { return false; }

		// Bail if payload version is unsupported
		if ( self::PAYLOAD_VERSION !== (int) $payload[ 'v' ] ) { return false; }

		// Bail if OpenSSL is not available
		if ( ! $this->is_openssl_available() ) { return false; }

		// Get encrypted data
		$iv = base64_decode( (string) $payload[ 'iv' ], true );
		$tag = base64_decode( (string) $payload[ 'tag' ], true );
		$cipher = base64_decode( (string) $payload[ 'cipher' ], true );

		// Bail if decoding failed
		if ( false === $iv || false === $tag || false === $cipher ) { return false; }

		// Bail if IV or tag length is invalid
		if ( self::IV_LENGTH !== strlen( $iv ) || self::TAG_LENGTH !== strlen( $tag ) ) { return false; }

		// Decrypt password, which fails when the encrypted data was changed
		$plaintext = openssl_decrypt(
			$cipher,
			'aes-256-gcm',
			$this->get_encryption_key(),
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);

		// Bail if decryption failed
		if ( false === $plaintext ) { return false; }

		return $plaintext;
	}



	/**
	 * Whether an encrypted account password is stored in the session.
	 */
	public function has_stored_password() {
		// Bail if persistence is disabled
		if ( ! $this->is_persistence_enabled() ) { return false; }

		$payload = $this->get_stored_payload();

		return is_array( $payload ) && ! empty( $payload[ 'cipher' ] );
	}

	/**
	 * Get the encrypted password payload from the session.
	 *
	 * @return  array|null
	 */
	public function get_stored_payload() {
		// Bail if WC or session not available yet
		if ( ! function_exists( 'WC' ) || ! isset( WC()->session ) ) { return null; }

		$payload = WC()->session->get( $this->get_session_storage_key() );

		// Bail if payload is missing or invalid
		if ( ! is_array( $payload ) ) { return null; }

		return $payload;
	}

	/**
	 * Encrypt and save a password to the session.
	 *
	 * @param   string  $plaintext  The password to store.
	 *
	 * @return  bool  True when saved, false otherwise.
	 */
	public function save_password( $plaintext ) {
		// Bail if persistence is disabled
		if ( ! $this->is_persistence_enabled() ) { return false; }

		// Bail if WC or session not available yet
		if ( ! function_exists( 'WC' ) || ! isset( WC()->session ) ) { return false; }

		// Bail if password is empty
		if ( '' === (string) $plaintext ) { return false; }

		// Encrypt password
		$payload = $this->encrypt_password( $plaintext );

		// Bail if encryption failed
		if ( is_wp_error( $payload ) ) { return false; }

		WC()->session->set( $this->get_session_storage_key(), $payload );

		return true;
	}

	/**
	 * Remove the encrypted account password from the session.
	 */
	public function clear_stored_password() {
		// Bail if WC or session not available yet
		if ( ! function_exists( 'WC' ) || ! isset( WC()->session ) ) { return; }

		WC()->session->__unset( $this->get_session_storage_key() );
	}

	/**
	 * Merge a stored password into checkout posted data when the field was left empty.
	 *
	 * @param   array  $data  Checkout posted data.
	 *
	 * @return  array
	 */
	public function maybe_merge_into_checkout_posted_data( $data ) {
		// Bail if persistence is disabled
		if ( ! $this->is_persistence_enabled() ) { return $data; }

		// Bail if customer is logged in
		if ( is_user_logged_in() ) { return $data; }

		// Bail if create account is not requested and registration is not required
		if ( empty( $data[ 'createaccount' ] ) && ! WC()->checkout()->is_registration_required() ) { return $data; }

		// Bail if a password was already posted
		if ( ! empty( $data[ 'account_password' ] ) ) { return $data; }

		// Bail if no stored password
		if ( ! $this->has_stored_password() ) { return $data; }

		// Get password
		$plaintext = $this->decrypt_password( $this->get_stored_payload() );

		// Maybe clear corrupt or undecryptable payload
		if ( false === $plaintext || '' === $plaintext ) {
			$this->clear_stored_password();
			return $data;
		}

		// Passwords are encrypted with slashes on account creation, same as in `WC_Checkout::get_posted_data()`
		$data[ 'account_password' ] = wp_slash( $plaintext );

		return $data;
	}

}
