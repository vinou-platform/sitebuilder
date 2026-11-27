<?php
namespace Vinou\SiteBuilder\Processors;

use \Vinou\ApiConnector\Services\ServiceLocator;
use \Vinou\ApiConnector\Session\Session;
use \Vinou\ApiConnector\Tools\Helper;
use \Vinou\SiteBuilder\Newsletter\ProviderInterface;
use \Vinou\SiteBuilder\Newsletter\CleverReach;
use \Monolog\Logger;
use \Monolog\Handler\RotatingFileHandler;

/**
 * Newsletter signup and unsubscription with confirmation mails (double opt-in / opt-out).
 *
 * Registered as processor "newsletter". Routes call subscribe() or unsubscribe() via dataProcessing:
 *
 *   newsletter:
 *     template: 'Newsletter/Subscribe.twig'
 *     method: all
 *     dataProcessing:
 *       newsletter:
 *         processor: newsletter
 *         function: subscribe
 *         postParams: newsletter_submitted,email,firstname,lastname,website,form_time,require_name
 *
 * Settings: top-level block "newsletter" in config/settings.yml, see \Vinou\SiteBuilder\Newsletter\CleverReach.
 *
 * Spam protection without captcha: honeypot field "website", minimum fill time, attempts per session and per
 * IP address. IP addresses are stored only as HMAC hash in Cache/Newsletter/ (protected by .htaccess).
 * Rejected requests get the regular success answer so bots learn nothing. No address is written to the log.
 *
 * Result of both functions (null if the form was not submitted):
 *   status  success | invalid | error
 *   errors  field => 'invalid' | 'required'
 *   values  sanitized input for refilling the form
 */
class Newsletter implements ProcessorInterface {

	/** Minimum seconds between rendering the form and submitting it. */
	const MIN_FILL_SECONDS = 3;
	const ATTEMPT_WINDOW = 3600;
	const MAX_ATTEMPTS_PER_SESSION = 5;
	/** Signups and unsubscriptions together per IP address and window. */
	const MAX_ATTEMPTS_PER_IP = 3;
	const MAX_NAME_LENGTH = 100;

	/** @var array<string, class-string<ProviderInterface>> */
	const PROVIDERS = [
		'cleverreach' => CleverReach::class
	];

	private ?ProviderInterface $provider = null;
	private ?Logger $logger = null;

	public function subscribe($data = []): ?array {
		if (empty($data['newsletter_submitted']))
			return null;

		if (!$this->loadProvider())
			return $this->result('error');

		$values = [
			'email' => trim((string)($data['email'] ?? '')),
			'firstname' => $this->cleanName($data['firstname'] ?? ''),
			'lastname' => $this->cleanName($data['lastname'] ?? '')
		];

		if ($this->isSpam($data)) {
			$this->log('info', 'Signup rejected by spam check');
			return $this->result('success');
		}

		$errors = [];
		if (!$this->isValidEmail($values['email']))
			$errors['email'] = 'invalid';
		if (!empty($data['require_name'])) {
			if ($values['firstname'] === '')
				$errors['firstname'] = 'required';
			if ($values['lastname'] === '')
				$errors['lastname'] = 'required';
		}
		if (!empty($errors))
			return $this->result('invalid', $errors, $values);

		$this->countAttempt();

		try {
			$this->provider->subscribe($values['email'], [
				'firstname' => $values['firstname'],
				'lastname' => $values['lastname']
			], $this->requestData());
		} catch (\Exception $e) {
			$this->log('error', 'Signup failed: ' . $e->getMessage());
			return $this->result('error', [], $values);
		}

		$this->log('info', 'Signup accepted by provider');
		return $this->result('success');
	}

	/**
	 * "success" is returned whether or not the address is subscribed, so the form reveals nothing.
	 */
	public function unsubscribe($data = []): ?array {
		if (empty($data['newsletter_unsubscribe']))
			return null;

		if (!$this->loadProvider())
			return $this->result('error');

		$values = ['email' => trim((string)($data['email'] ?? ''))];

		if ($this->isSpam($data)) {
			$this->log('info', 'Unsubscribe rejected by spam check');
			return $this->result('success');
		}

		if (!$this->isValidEmail($values['email']))
			return $this->result('invalid', ['email' => 'invalid'], $values);

		$this->countAttempt();

		try {
			$this->provider->unsubscribe($values['email'], $this->requestData());
		} catch (\Exception $e) {
			$this->log('error', 'Unsubscribe failed: ' . $e->getMessage());
			return $this->result('error', [], $values);
		}

		$this->log('info', 'Unsubscribe accepted by provider');
		return $this->result('success');
	}

	private function loadProvider(): bool {
		if ($this->provider)
			return true;

		try {
			$config = (array)(ServiceLocator::get('Settings')->get('newsletter') ?? []);
			$name = $config['provider'] ?? '';
			if (!isset(self::PROVIDERS[$name]))
				throw new \InvalidArgumentException('newsletter.provider "' . $name . '" unknown in config/settings.yml');

			$class = self::PROVIDERS[$name];
			$this->provider = new $class((array)($config[$name] ?? []), (string)($config['source'] ?? 'Website'));
		} catch (\Exception $e) {
			$this->log('error', 'Configuration: ' . $e->getMessage());
			return false;
		}
		return true;
	}

	private function result(string $status, array $errors = [], array $values = []): array {
		return ['status' => $status, 'errors' => $errors, 'values' => $values];
	}

	private function isValidEmail(string $email): bool {
		return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
	}

	private function cleanName($value): string {
		$value = trim(strip_tags((string)$value));
		$value = (string)preg_replace('/\s+/u', ' ', $value);
		return mb_substr($value, 0, self::MAX_NAME_LENGTH);
	}

	private function requestData(): array {
		$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
		return [
			'user_ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
			'referer' => $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?'),
			'user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)
		];
	}

	// Spam protection

	private function isSpam(array $data): bool {
		if (!empty($data['website']))
			return true;

		$renderedAt = (int)($data['form_time'] ?? 0);
		if ($renderedAt <= 0 || time() - $renderedAt < self::MIN_FILL_SECONDS)
			return true;

		if (count($this->recent((array)(Session::getValue('newsletterAttempts') ?? []))) >= self::MAX_ATTEMPTS_PER_SESSION)
			return true;

		$store = $this->readIpStore();
		return count($store[$this->ipHash()] ?? []) >= self::MAX_ATTEMPTS_PER_IP;
	}

	private function countAttempt(): void {
		$attempts = $this->recent((array)(Session::getValue('newsletterAttempts') ?? []));
		$attempts[] = time();
		Session::setValue('newsletterAttempts', array_slice($attempts, -self::MAX_ATTEMPTS_PER_SESSION));

		$handle = @fopen($this->ipStoreFile(), 'c+');
		if (!$handle) {
			$this->log('error', 'IP rate limit store not writable');
			return;
		}
		flock($handle, LOCK_EX);
		$content = stream_get_contents($handle);
		$store = $content ? (json_decode($content, true) ?: []) : [];
		// Drop expired entries so the file stays small.
		foreach ($store as $hash => $times) {
			$store[$hash] = $this->recent((array)$times);
			if (empty($store[$hash]))
				unset($store[$hash]);
		}
		$store[$this->ipHash()][] = time();
		ftruncate($handle, 0);
		rewind($handle);
		fwrite($handle, (string)json_encode($store));
		fflush($handle);
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	private function readIpStore(): array {
		$file = $this->ipStoreFile();
		if (!is_file($file))
			return [];
		$store = json_decode((string)file_get_contents($file), true) ?: [];
		foreach ($store as $hash => $times)
			$store[$hash] = $this->recent((array)$times);
		return $store;
	}

	private function recent(array $timestamps): array {
		$from = time() - self::ATTEMPT_WINDOW;
		return array_values(array_filter($timestamps, function($ts) use ($from) {
			return (int)$ts > $from;
		}));
	}

	/** IP address only as keyed hash - not reversible without the provider secret. */
	private function ipHash(): string {
		return hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), $this->provider ? $this->provider->hashKey() : 'newsletter');
	}

	private function ipStoreFile(): string {
		$dir = Helper::getNormDocRoot() . 'Cache/Newsletter';
		if (!is_dir($dir))
			mkdir($dir, 0755, true);
		if (!is_file($dir . '/.htaccess'))
			file_put_contents($dir . '/.htaccess', "Require all denied\n");
		return $dir . '/ratelimit.json';
	}

	private function log(string $level, string $message): void {
		if (!$this->logger) {
			$logDir = Helper::getNormDocRoot() . (defined('VINOU_LOG_DIR') ? VINOU_LOG_DIR : 'logs/');
			if (!is_dir($logDir))
				mkdir($logDir, 0755, true);
			$this->logger = new Logger('newsletter');
			$this->logger->pushHandler(new RotatingFileHandler($logDir . 'newsletter.log', 30, Logger::INFO));
		}
		$this->logger->{$level}($message);
	}
}
