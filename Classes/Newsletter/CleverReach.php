<?php
namespace Vinou\SiteBuilder\Newsletter;

/**
 * CleverReach REST API v3 provider (client credentials, double opt-in via form).
 *
 * Settings (config/settings.yml):
 *
 *   newsletter:
 *     provider: cleverreach
 *     cleverreach:
 *       client_id: '…'
 *       client_secret: '…'
 *       group_id: 123456      # receiver list
 *       form_id: 654321       # form with opt-in and opt-out mails
 *       attributes:           # global CleverReach attributes (optional)
 *         firstname: firstname
 *         lastname: lastname
 */
class CleverReach implements ProviderInterface {

	const API_BASE = 'https://rest.cleverreach.com/v3/';
	const TOKEN_URL = 'https://rest.cleverreach.com/oauth/token.php';
	const TIMEOUT = 10;

	private array $config;
	private string $source;
	private ?string $token = null;

	public function __construct(array $config, string $source) {
		foreach (['client_id', 'client_secret', 'group_id', 'form_id'] as $key) {
			if (empty($config[$key]))
				throw new \InvalidArgumentException('newsletter.cleverreach.' . $key . ' missing in config/settings.yml');
		}
		$this->config = $config;
		$this->source = $source;
	}

	public function subscribe(string $email, array $attributes, array $request): void {
		$groupId = (int)$this->config['group_id'];
		$existing = $this->findReceiver($email);
		$isActive = $existing !== null && !empty($existing['activated']) && empty($existing['deactivated']);

		$receiver = ['email' => $email, 'source' => $this->source];
		$global = [];
		foreach (['firstname', 'lastname'] as $field) {
			$attribute = $this->config['attributes'][$field] ?? null;
			if ($attribute && !empty($attributes[$field]))
				$global[$attribute] = $attributes[$field];
		}
		if (!empty($global))
			$receiver['global_attributes'] = $global;

		// Status fields only for new receivers - for existing ones they would change the status.
		if ($existing === null) {
			$receiver['registered'] = time();
			$receiver['activated'] = 0;
		}

		$this->request('POST', 'groups/' . $groupId . '/receivers/upsert', [$receiver]);

		if (!$isActive)
			$this->sendFormMail('activate', $email, $request);
	}

	public function unsubscribe(string $email, array $request): void {
		$existing = $this->findReceiver($email);
		if ($existing !== null && !empty($existing['activated']) && empty($existing['deactivated']))
			$this->sendFormMail('deactivate', $email, $request);
	}

	public function hashKey(): string {
		return (string)$this->config['client_secret'];
	}

	private function findReceiver(string $email): ?array {
		$result = $this->request('GET', 'groups.json/' . (int)$this->config['group_id'] . '/receivers/' . rawurlencode($email), null, [200, 404]);
		return $result['code'] === 200 ? (array)$result['body'] : null;
	}

	private function sendFormMail(string $type, string $email, array $request): void {
		$this->request('POST', 'forms.json/' . (int)$this->config['form_id'] . '/send/' . $type, [
			'email' => $email,
			'doidata' => $request
		]);
	}

	private function accessToken(): string {
		if ($this->token)
			return $this->token;

		$ch = curl_init(self::TOKEN_URL);
		curl_setopt_array($ch, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'client_credentials']),
			CURLOPT_USERPWD => $this->config['client_id'] . ':' . $this->config['client_secret'],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT
		]);
		$response = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		$data = is_string($response) ? json_decode($response, true) : null;
		if ($code !== 200 || empty($data['access_token']))
			throw new \RuntimeException('CleverReach token request failed (HTTP ' . $code . ')');

		return $this->token = $data['access_token'];
	}

	/**
	 * @return array{code: int, body: mixed}
	 */
	private function request(string $method, string $path, ?array $payload = null, array $okCodes = [200]): array {
		$ch = curl_init(self::API_BASE . $path);
		$headers = ['Authorization: Bearer ' . $this->accessToken(), 'Accept: application/json'];
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT
		]);
		if ($payload !== null) {
			$headers[] = 'Content-Type: application/json';
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		$response = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		$body = is_string($response) ? json_decode($response, true) : null;
		if (!in_array($code, $okCodes, true)) {
			// Never log the address: mask it in the path.
			$safePath = preg_replace('~/receivers/[^/]+$~', '/receivers/{email}', $path);
			throw new \RuntimeException('CleverReach ' . $method . ' ' . $safePath . ' returned HTTP ' . $code . ' ' . ($body['error']['message'] ?? ''));
		}

		return ['code' => $code, 'body' => $body];
	}
}
