<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RuntimeException;

/**
 * Loads validated Bitbucket Cloud API token and resource-scoped access token credentials from Core's scoped store.
 */
final readonly class BitbucketCredentialLoader {

	public function __construct( private ProviderCredentialStore $credentials ) {
	}

	/**
	 * Load one saved Bitbucket credential by identifier.
	 *
	 * @throws BitbucketCredentialException When the store is unavailable or the stored material is invalid.
	 */
	public function load( string $credential_id ): BitbucketCredential {
		$credential_id = trim( $credential_id );

		if ( '' === $credential_id ) {
			throw BitbucketCredentialException::not_usable();
		}

		try {
			$material = $this->credentials->credential_material( $credential_id );
		} catch ( RuntimeException ) {
			throw BitbucketCredentialException::store_unavailable();
		}

		$kind = $material['kind'] ?? null;
		if ( ! is_array( $material )
			|| ProviderCode::parse( 'bb' )->value !== ( $material['provider'] ?? null )
			|| ! is_string( $kind )
			|| ! in_array( $kind, BitbucketCredentialPolicy::CREDENTIAL_KINDS, true )
			|| ! is_array( $material['configuration'] ?? null )
		) {
			throw BitbucketCredentialException::not_usable();
		}

		$configuration = $material['configuration'];

		return BitbucketCredential::from_material(
			$configuration['workspace'] ?? null,
			BitbucketCredentialPolicy::KIND_API_TOKEN === $kind ? ( $configuration['email'] ?? null ) : null,
			$material['secret'] ?? null,
			$kind,
			BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN === $kind ? ( $configuration['project'] ?? null ) : null,
			BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN === $kind ? ( $configuration['repository'] ?? null ) : null
		);
	}
}
