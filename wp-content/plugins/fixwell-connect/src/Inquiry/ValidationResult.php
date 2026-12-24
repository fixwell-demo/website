<?php
/**
 * Validation outcome.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

use LogicException;

/**
 * Either an Inquiry or the errors that prevented one.
 */
final class ValidationResult {

	/**
	 * Use success() or failure().
	 *
	 * @param Inquiry|null          $inquiry The accepted inquiry.
	 * @param array<string, string> $errors  Field name to error code.
	 */
	private function __construct(
		private readonly ?Inquiry $inquiry,
		private readonly array $errors
	) {}

	/**
	 * An accepted submission.
	 *
	 * @param Inquiry $inquiry The inquiry.
	 */
	public static function success( Inquiry $inquiry ): self {
		return new self( $inquiry, array() );
	}

	/**
	 * A refused submission.
	 *
	 * @param array<string, string> $errors Field name to error code, not empty.
	 * @throws LogicException When there is no error.
	 */
	public static function failure( array $errors ): self {
		if ( array() === $errors ) {
			throw new LogicException( 'A failure needs at least one error.' );
		}

		return new self( null, $errors );
	}

	/**
	 * Whether there is an inquiry.
	 */
	public function is_valid(): bool {
		return null !== $this->inquiry;
	}

	/**
	 * The accepted inquiry.
	 *
	 * @throws LogicException When the submission was refused.
	 */
	public function inquiry(): Inquiry {
		if ( null === $this->inquiry ) {
			throw new LogicException( 'An invalid submission has no inquiry.' );
		}

		return $this->inquiry;
	}

	/**
	 * Field name to error code; empty when valid.
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}
}
