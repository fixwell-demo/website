<?php
/**
 * Inquiry value object.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

/**
 * One contact form submission, with the data fields of the `inquiry.created` contract. It has no
 * id: that is assigned when it is stored. Build it from untrusted data with InquiryValidator only.
 */
final class Inquiry {

	/**
	 * Holds values that are already validated.
	 *
	 * @param string      $name           1 to 120 characters.
	 * @param string      $email          At most 254 characters.
	 * @param string|null $phone          At most 40 characters.
	 * @param string      $service        One of InquiryValidator::SERVICES.
	 * @param string      $message        1 to 2000 characters, lines separated by "\n".
	 * @param string|null $preferred_date YYYY-MM-DD.
	 * @param string|null $postcode       At most 16 characters.
	 * @param bool        $consent        True when the box was ticked.
	 * @param string|null $page_url       Address of the page with the form, at most 300 characters.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $email,
		public readonly ?string $phone,
		public readonly string $service,
		public readonly string $message,
		public readonly ?string $preferred_date,
		public readonly ?string $postcode,
		public readonly bool $consent,
		public readonly ?string $page_url
	) {}
}
