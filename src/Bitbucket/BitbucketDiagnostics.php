<?php

declare(strict_types=1);

namespace RAN\Booster\Bitbucket;

use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderDiagnosticBudgetExceeded;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RuntimeException;
use Throwable;

/**
 * Bounded credential and repository reachability diagnostics for Bitbucket Cloud.
 */
final readonly class BitbucketDiagnostics implements ProviderDiagnostics {

	public function __construct(
		private BitbucketCredentialValidator $credentials,
		private BitbucketRepositoryBrowser $browser
	) {
	}

	public function diagnose( ProviderDiagnosticRequest $request ): array {
		return array(
			$this->credential_result( $request ),
			$this->repository_result( $request ),
		);
	}

	private function credential_result( ProviderDiagnosticRequest $request ): ProviderDiagnosticResult {
		$credential_id = $request->get_credential_id();
		if ( null === $credential_id ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::NOT_CONFIGURED,
				'bb.credential.not_configured',
				'No Bitbucket credential was selected.',
				'Select a credential to verify access to private repositories.'
			);
		}

		try {
			$result = $this->credentials->validate_credential( $credential_id, $request->claim_remote_call(), 65536 );
		} catch ( ProviderDiagnosticBudgetExceeded ) {
			return $this->budget_result( 'bb.credential.budget_exhausted' );
		} catch ( Throwable $failure ) {
			return $this->unavailable_result( 'bb.credential.unavailable', 'Bitbucket credential validation could not be completed.', $failure );
		}

		if ( $result->is_valid() ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::PASSED,
				'bb.credential.valid',
				'Bitbucket accepted the selected credential.',
				'No action is needed.'
			);
		}

		$carried_failure = null !== $result->failure ? new ProviderRequestFailed( $result->failure ) : null;

		if ( CredentialValidationResult::RATE_LIMITED === $result->reason ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'bb.credential.rate_limited',
				'Bitbucket rate-limited credential validation.',
				'Try the check again after the rate limit resets.',
				$carried_failure
			);
		}

		if ( in_array(
			$result->reason,
			array(
				CredentialValidationResult::UNAVAILABLE,
				CredentialValidationResult::INVALID_RESPONSE,
			),
			true
		) ) {
			return $this->unavailable_result( 'bb.credential.unavailable', 'Bitbucket credential validation could not be completed.', $carried_failure );
		}

		$kind = $this->credentials->describe_credential_kind( $credential_id );

		if ( 'permission_denied' === $result->failure?->reason ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.credential.denied',
				'Bitbucket denied access with the selected credential.',
				match ( $kind ) {
					BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN => 'Check the repository access token permissions and repository slug.',
					BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN    => 'Check the project access token permissions and project key.',
					BitbucketCredentialPolicy::KIND_WORKSPACE_ACCESS_TOKEN  => 'Check the workspace access token permissions and workspace access.',
					default                                                 => 'Check the API token scope and workspace access.',
				},
				$carried_failure
			);
		}

		if ( 404 === $result->failure?->http_status ) {
			list( $code, $message, $remediation ) = match ( $kind ) {
				BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN => array( 'bb.credential.repository_not_found', 'Bitbucket could not find the configured repository.', 'Check the workspace slug, repository slug, and repository access token.' ),
				BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN    => array( 'bb.credential.project_not_found', 'Bitbucket could not find the configured workspace or project.', 'Check the workspace slug, project key, and project access token.' ),
				default                                                 => array( 'bb.credential.workspace_not_found', 'Bitbucket could not find the configured workspace.', 'Check the workspace slug and credential access.' ),
			};

			return new ProviderDiagnosticResult( ProviderDiagnosticResult::FAILED, $code, $message, $remediation, $carried_failure );
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::FAILED,
			'bb.credential.invalid',
			'Bitbucket did not accept the selected credential.',
			match ( $kind ) {
				BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN => 'Check the workspace, repository slug, access token, permissions, and expiry.',
				BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN    => 'Check the workspace, project key, access token, permissions, and expiry.',
				BitbucketCredentialPolicy::KIND_WORKSPACE_ACCESS_TOKEN  => 'Check the workspace, access token, permissions, and expiry.',
				default                                                 => 'Check the workspace, account email, API token, scope, and expiry.',
			},
			$carried_failure
		);
	}

	private function repository_result( ProviderDiagnosticRequest $request ): ProviderDiagnosticResult {
		$repository = $request->get_repository();
		if ( null === $repository ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::NOT_CONFIGURED,
				'bb.repository.not_configured',
				'No Bitbucket repository was selected for the reachability check.',
				'Select a repository to verify its visibility and scope.'
			);
		}

		try {
			$this->browser->repository( $repository, $request->get_credential_id(), $request->claim_remote_call(), 65536 );
		} catch ( ProviderDiagnosticBudgetExceeded ) {
			return $this->budget_result( 'bb.repository.budget_exhausted' );
		} catch ( RuntimeException $exception ) {
			return $this->repository_failure( $exception, $request->get_credential_id() );
		} catch ( Throwable $failure ) {
			return $this->unavailable_result( 'bb.repository.unavailable', 'Bitbucket repository access could not be completed.', $failure );
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'bb.repository.reachable',
			'Bitbucket returned the selected repository.',
			'No action is needed.'
		);
	}

	private function repository_failure( RuntimeException $exception, ?string $credential_id = null ): ProviderDiagnosticResult {
		$code = (int) $exception->getCode();

		if ( 429 === $code || in_array( ProviderFailure::carried( $exception )?->reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'bb.repository.rate_limited',
				'Bitbucket rate-limited the repository check.',
				'Try the check again after the rate limit resets.',
				$exception
			);
		}

		$kind = null !== $credential_id ? $this->credentials->describe_credential_kind( $credential_id ) : null;

		if ( 401 === $code ) {
			$remediation = match ( $kind ) {
				BitbucketCredentialPolicy::KIND_REPOSITORY_ACCESS_TOKEN => 'Check the workspace, repository slug, access token, and expiry.',
				BitbucketCredentialPolicy::KIND_PROJECT_ACCESS_TOKEN    => 'Check the workspace, project key, access token, and expiry.',
				BitbucketCredentialPolicy::KIND_WORKSPACE_ACCESS_TOKEN  => 'Check the workspace, access token, and expiry.',
				default                                                 => 'Check the workspace, account email, API token, and expiry.',
			};

			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.repository.credential_rejected',
				'Bitbucket rejected the selected credential.',
				$remediation,
				$exception
			);
		}

		if ( 403 === $code ) {
			$remediation = null !== $kind && BitbucketCredentialPolicy::is_access_token_kind( $kind )
				? 'Check the access token permissions and repository scope.'
				: 'Check the API token scope and workspace access.';

			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.repository.denied',
				'Bitbucket denied access to the selected repository.',
				$remediation,
				$exception
			);
		}

		if ( 404 === $code ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.repository.not_found',
				'Bitbucket could not find the selected repository with this credential.',
				'Check the repository name, workspace, and credential access.',
				$exception
			);
		}

		if ( $code >= 400 && $code < 500 ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'bb.repository.request_invalid',
				'Bitbucket could not accept the selected repository check.',
				'Check the repository name, default branch, workspace, and selected credential.',
				$exception
			);
		}

		if ( $code >= 500 && $code <= 599 ) {
			return $this->unavailable_result( 'bb.repository.server_error', 'Bitbucket repository access could not be completed.', $exception );
		}

		return $this->unavailable_result( 'bb.repository.unavailable', 'Bitbucket repository access could not be completed.', $exception );
	}

	private function budget_result( string $code ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			$code,
			'This Bitbucket check was not run because the diagnostic budget was exhausted.',
			'Run diagnostics again after other provider requests have completed.'
		);
	}

	private function unavailable_result( string $code, string $message, ?Throwable $failure = null ): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			$code,
			$message,
			'Try again and check Bitbucket service status if the problem continues.',
			$failure
		);
	}
}
