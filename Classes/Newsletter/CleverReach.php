<?php
namespace Vinou\SiteBuilder\Newsletter;

/**
 * CleverReach REST API provider (client credentials). Confirmation mails either via a form flow (current
 * CleverReach forms, UUID, endpoint /flow/flow/{id}/send) or via a classic form (numeric id, v3 forms API).
 *
 * Settings (config/settings.yml):
 *
 *   newsletter:
 *     provider: cleverreach
 *     cleverreach:
 *       client_id: '…'
 *       client_secret: '…'
 *       group_id: 123456      # receiver list
 *       flow_id: '15efe00b-…' # current CleverReach form (flow) with opt-in mail
 *       unsubscribe_flow_id: '…' # optional flow with opt-out mail
 *       form_id: 654321       # alternative: classic form with opt-in and opt-out mails
 *       attributes:           # global CleverReach attributes (optional)
 *         firstname: firstname
 *         lastname: lastname
 */
class CleverReach implements ProviderInterface {

	const API_BASE = 'https://rest.cleverreach.com/';
	const TOKEN_URL = 'https://rest.cleverreach.com/oauth/token.php';
	const TIMEOUT = 10;

	private array $config;
	private string $source;
	private ?string $token = null;

	public function __construct(array $config, string $source) {
		foreach (['client_id', 'client_secret', 'group_id'] as $key) {
			if (empty($config[$key]))
				throw new \InvalidArgumentException('newsletter.cleverreach.' . $key . ' missing in config/settings.yml');
		}
		if (empty($config['flow_id']) && empty($config['form_id']))
			throw new \InvalidArgumentException('newsletter.cleverreach.flow_id (or form_id) missing in config/settings.yml');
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

		$this->request('POST', 'v3/groups/' . $groupId . '/receivers/upsert', [$receiver]);

		if ($isActive)
			return;

		if (!empty($this->config['flow_id']))
			$this->sendFlowMail((string)$this->config['flow_id'], $email, $request);
		else
			$this->sendFormMail('activate', $email, $request);
	}

	public function unsubscribe(string $email, array $request): void {
		if (empty($this->config['unsubscribe_flow_id']) && empty($this->config['form_id']))
			throw new \InvalidArgumentException('newsletter.cleverreach.unsubscribe_flow_id (or form_id) missing in config/settings.yml');

		$existing = $this->findReceiver($email);
		if ($existing === null || empty($existing['activated']) || !empty($existing['deactivated']))
			return;

		if (!empty($this->config['unsubscribe_flow_id']))
			$this->sendFlowMail((string)$this->config['unsubscribe_flow_id'], $email, $request);
		else
			$this->sendFormMail('deactivate', $email, $request);
	}

	public function hashKey(): string {
		return (string)$this->config['client_secret'];
	}

	private function findReceiver(string $email): ?array {
		$result = $this->request('GET', 'v3/groups.json/' . (int)$this->config['group_id'] . '/receivers/' . rawurlencode($email), null, [200, 404]);
		return $result['code'] === 200 ? (array)$result['body'] : null;
	}

	private function sendFlowMail(string $flowId, string $email, array $request): void {
		if (!preg_match('/^[0-9a-f-]{36}$/i', $flowId))
			throw new \InvalidArgumentException('newsletter.cleverreach flow id is not a UUID');
		$this->request('POST', 'flow/flow/' . $flowId . '/send', [
			'receiver_id' => $email,
			'doidata' => $request
		]);
	}

	private function sendFormMail(string $type, string $email, array $request): void {
		$this->request('POST', 'v3/forms.json/' . (int)$this->config['form_id'] . '/send/' . $type, [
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
	private function request(string $method, string $path, ?array $payload = null, ?array $okCodes = null): array {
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
		$ok = $okCodes === null ? ($code >= 200 && $code < 300) : in_array($code, $okCodes, true);
		if (!$ok) {
			// Never log the address: mask it in the path.
			$safePath = preg_replace('~/receivers/[^/]+$~', '/receivers/{email}', $path);
			throw new \RuntimeException('CleverReach ' . $method . ' ' . $safePath . ' returned HTTP ' . $code . ' ' . (is_array($body) ? ($body['error']['message'] ?? '') : (string)$body));
		}

		return ['code' => $code, 'body' => $body];
	}
}
