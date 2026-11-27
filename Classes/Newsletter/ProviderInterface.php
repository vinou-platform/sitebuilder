<?php
namespace Vinou\SiteBuilder\Newsletter;

/**
 * Contract for newsletter providers used by \Vinou\SiteBuilder\Processors\Newsletter.
 *
 * Both methods must send a confirmation mail (double opt-in / opt-out) instead of changing the
 * subscription directly, and must throw an exception on any provider error.
 */
interface ProviderInterface {

	/**
	 * @param array<string, mixed> $config  Provider block from settings (e.g. newsletter.cleverreach).
	 * @param string $source  Label stored with the receiver (e.g. "Website example.com").
	 */
	public function __construct(array $config, string $source);

	/**
	 * Registers the address as inactive and sends the opt-in mail. Already active receivers get no new mail.
	 *
	 * @param array{firstname?: string, lastname?: string} $attributes
	 * @param array{user_ip: string, referer: string, user_agent: string} $request
	 */
	public function subscribe(string $email, array $attributes, array $request): void;

	/**
	 * Sends the opt-out mail if the address is subscribed and active. Does nothing otherwise.
	 *
	 * @param array{user_ip: string, referer: string, user_agent: string} $request
	 */
	public function unsubscribe(string $email, array $request): void;

	/**
	 * Secret used to hash IP addresses for rate limiting (never stored in clear text).
	 */
	public function hashKey(): string;
}
