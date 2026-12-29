<?php

/**
 * GOP (GreenWave Object Protocol) endpoint for the extracted lighting web UI.
 *
 * The extracted SPA speaks the bridge's native GOP protocol. The TCP bridge
 * exposes the same protocol at /gwr/gop.php, so this server keeps bren1818Proj's
 * transport, discovery, configuration and token handling and forwards each
 * command through them. Login/logout/change-password are handled locally
 * because the PHP app already owns the bridge token.
 */
class GopServer {
	const CONTENT_XML = 'text/xml; charset=utf-8';
	const READ_ONLY_COMMANDS = [
		'AccountGetDetails', 'AccountGetExtras', 'AccountGetPreferences',
		'DeviceGetImage', 'DeviceGetInfo', 'DeviceGetPowerDNA', 'DeviceVirtualGetList',
		'GatewayGetFirmwareList', 'GatewayGetInfo', 'GatewayNetworkRecoveryProgressGet',
		'RoomGetCarousel', 'RoomGetList', 'SceneGetCarouselDevType', 'SceneGetCarouselRoom',
		'SceneGetIconList', 'SceneGetImage', 'SceneGetList',
		'UserGetListDefaultColors', 'UserGetListDefaultRooms', 'UserGetListProducts'
	];

	private $bridge;
	private $loginEmail;
	private $loginPassword;
	private $tokenSaver;
	private $logger;
	private $resolvedToken = null;

	public function __construct(Bridge $bridge, string $loginEmail = '', string $loginPassword = '', $tokenSaver = null, $logger = null){
		$this->bridge = $bridge;
		$this->loginEmail = $loginEmail;
		$this->loginPassword = $loginPassword;
		$this->tokenSaver = is_callable($tokenSaver) ? $tokenSaver : null;
		$this->logger = is_callable($logger) ? $logger : null;
	}

	/**
	 * Handle one GOP HTTP request using PHP's parsed request parameters.
	 */
	public function serve(): void {
		$cmd = '';
		$data = '';
		$fmt = 'xml';
		if(isset($_POST['cmd']) && $_POST['cmd'] !== ''){
			$cmd = (string)$_POST['cmd'];
		}elseif(isset($_GET['cmd'])){
			$cmd = (string)$_GET['cmd'];
		}
		if(isset($_POST['data'])){
			$data = (string)$_POST['data'];
		}elseif(isset($_GET['data'])){
			$data = (string)$_GET['data'];
		}
		if(isset($_POST['fmt'])){
			$fmt = (string)$_POST['fmt'];
		}elseif(isset($_GET['fmt'])){
			$fmt = (string)$_GET['fmt'];
		}

		$result = $this->handle($cmd, $data, $fmt);
		http_response_code($result['status']);
		header('Content-Type: '.$result['contentType']);
		header('Cache-Control: no-store, no-cache, must-revalidate');
		header('X-Content-Type-Options: nosniff');
		echo $result['body'];
	}

	/**
	 * @return array{status:int,contentType:string,body:string}
	 */
	public function handle(string $cmd, string $data, string $fmt = 'xml'): array {
		$cmd = trim($cmd);
		$fmt = strtolower(trim($fmt));
		$isImage = ($fmt === 'image') || $cmd === 'DeviceGetImage' || $cmd === 'SceneGetImage';
		$forwardFmt = $isImage ? 'image' : 'xml';

		if($cmd === ''){
			return $this->xmlResult($this->errorGip(400));
		}
		if($cmd !== 'GWRLogin' && $cmd !== 'GWRLogout' && $cmd !== 'AccountEdit'){
			if(!$this->isReadOnlyCommand($cmd)) $this->log('GOP '.$cmd);
		}

		if($cmd === 'GWRLogin'){
			return $this->xmlResult($this->handleLogin($data));
		}
		if($cmd === 'GWRLogout'){
			return $this->xmlResult($this->okGip());
		}
		if($cmd === 'AccountEdit'){
			// The bridge's cloud account/password does not apply to this local app.
			$token = $this->resolveToken();
			if($token === null) return $this->xmlResult($this->errorGip(401));
			return $this->xmlResult($this->tokenGip($token));
		}

		if(!$this->isXmlData($data)){
			$this->log('GOP '.$cmd.' rejected: invalid XML data');
			return $this->xmlResult($this->errorGip(400));
		}

		$token = $this->resolveToken();
		if($token === null){
			$this->log('GOP '.$cmd.' failed: no bridge token available');
			return $this->xmlResult($this->failureResult($cmd, $data, 401));
		}

		$forwardData = $this->replaceToken($data, $token);
		$body = $this->bridge->sendRaw($cmd, $forwardData, $forwardFmt);

		if($isImage){
			return $this->imageResult($cmd, $body);
		}

		// If the stored token was rejected, log in once more and retry.
		if(is_string($body) && $this->isAuthFailure($body, $cmd)){
			$fresh = $this->refreshToken();
			if($fresh !== null && $fresh !== $token){
				$this->log('GOP '.$cmd.' retry after bridge rejected configured token');
				$forwardData = $this->replaceToken($data, $fresh);
				$body = $this->bridge->sendRaw($cmd, $forwardData, $forwardFmt);
			}
		}

		if(!is_string($body) || trim($body) === ''){
			$this->log('GOP '.$cmd.' failed: no response from bridge');
			return $this->xmlResult($this->failureResult($cmd, $data, 502));
		}

		$trim = ltrim($body, "\xEF\xBB\xBF \t\r\n");
		if($cmd === 'GWRBatch'){
			// A batch must answer with <gwrcmds>; wrap a bridge-level <gip> error if needed.
			if(!preg_match('/^<\?xml[^>]*\?>\s*<gwrcmds\b|^<gwrcmds\b/i', $trim)){
				$rc = $this->extractRc($trim);
				$this->log('GOP GWRBatch failed: unexpected bridge response (rc '.$rc.')');
				return $this->xmlResult($this->errorBatch($data, $rc ?: 502));
			}
			return $this->xmlResult($body);
		}

		if(!preg_match('/^<\?xml[^>]*\?>\s*<gip\b|^<gip\b/i', $trim)){
			$this->log('GOP '.$cmd.' failed: invalid bridge response');
			return $this->xmlResult($this->errorGip(502));
		}
		return $this->xmlResult($body);
	}

	private function handleLogin(string $data): string {
		$email = $this->xmlField($data, 'email');
		$password = $this->xmlField($data, 'password');
		$token = $this->resolveToken($email, $password);
		if($token === null){
			$this->log('GOP GWRLogin failed: no bridge token available');
			return $this->errorGip(500);
		}
		return $this->tokenGip($token);
	}

	private function resolveToken(?string $email = null, ?string $password = null): ?string {
		if($this->resolvedToken !== null) return $this->resolvedToken;

		$configured = trim($this->bridge->token());
		if($this->isUsableToken($configured)){
			return $this->resolvedToken = $configured;
		}

		$candidates = [];
		if($email !== null && trim($email) !== ''){
			$candidates[] = [trim($email), (string)$password];
		}
		if(trim($this->loginEmail) !== ''){
			$candidates[] = [$this->loginEmail, $this->loginPassword];
		}
		// Last resort for a bridge with a freshly-emptied token file: the bridge's
		// local web-UI default account, also used by the extracted SPA.
		$candidates[] = ['admin', 'admin'];

		$seen = [];
		foreach($candidates as $pair){
			$key = $pair[0]."\0".$pair[1];
			if(isset($seen[$key])) continue;
			$seen[$key] = true;
			try {
				$token = $this->bridge->login($pair[0], $pair[1]);
			}catch(Throwable $e){
				$token = null;
			}
			if(is_string($token) && $this->isUsableToken($token)){
				$this->bridge->setToken($token);
				$this->persistToken($token);
				return $this->resolvedToken = $token;
			}
		}
		return null;
	}

	/**
	 * Try logging in again after the bridge rejected the current token.
	 */
	private function refreshToken(): ?string {
		$this->resolvedToken = null;
		$candidates = [];
		if(trim($this->loginEmail) !== ''){
			$candidates[] = [trim($this->loginEmail), $this->loginPassword];
		}
		$candidates[] = ['admin', 'admin'];

		$seen = [];
		foreach($candidates as $pair){
			$key = $pair[0]."\0".$pair[1];
			if(isset($seen[$key])) continue;
			$seen[$key] = true;
			try {
				$token = $this->bridge->login($pair[0], $pair[1]);
			}catch(Throwable $e){
				$token = null;
			}
			if(is_string($token) && $this->isUsableToken($token)){
				$this->bridge->setToken($token);
				$this->persistToken($token);
				return $this->resolvedToken = $token;
			}
		}
		return null;
	}

	private function isAuthFailure(string $body, string $cmd): bool {
		$trim = ltrim($body, "\xEF\xBB\xBF \t\r\n");
		// A batch normally answers with <gwrcmds>; a bare <gip> error means the
		// bridge refused the whole batch before running any sub-command.
		if($cmd !== 'GWRBatch' && stripos($trim, '<gip') === false) return false;
		if($cmd === 'GWRBatch' && stripos($trim, '<gwrcmds') !== false) return false;
		$rc = $this->extractRc($trim);
		return $rc === 401 || $rc === 403;
	}

	private function persistToken(string $token): void {
		if($this->tokenSaver === null) return;
		try {
			call_user_func($this->tokenSaver, $token);
		}catch(Throwable $e){
			// A read-only token file must not break requests; login can be repeated.
		}
	}

	private function isUsableToken(string $token): bool {
		$token = trim($token);
		if($token === '') return false;
		return $token !== 'PASTE_TOKEN_HERE_IF_NOT_USING_TOKEN_FILE';
	}

	private function replaceToken(string $data, string $token): string {
		$replacement = '<token>'.htmlspecialchars($token, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</token>';
		$out = preg_replace('#<token\b[^>]*>.*?</token>|<token\b[^>]*/>#s', $replacement, $data, -1, $count);
		if(!is_string($out)) return $data;
		if($count === 0 && stripos(ltrim($data), '<gwrcmds') !== 0){
			// Tolerate payloads without a <token> element by inserting one
			// right after <version> when the document is a single <gip>.
			$out = preg_replace('#(<version>[^<]*</version>)#i', '$1'.$replacement, $out, 1);
			if(!is_string($out)) return $data;
		}
		return $out;
	}

	private function isXmlData(string $data): bool {
		if(trim($data) === '') return false;
		$previous = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($data, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if($xml === false) return false;
		$root = strtolower($xml->getName());
		return $root === 'gip' || $root === 'gwrcmds';
	}

	private function xmlField(string $data, string $name): ?string {
		if(trim($data) === '') return null;
		$previous = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($data, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if($xml === false) return null;
		return isset($xml->{$name}) ? (string)$xml->{$name} : null;
	}

	private function extractRc(string $xml): int {
		if(preg_match('#<rc>\s*(\d+)\s*</rc>#i', $xml, $m)) return (int)$m[1];
		return 0;
	}

	private function imageResult(string $cmd, $body): array {
		if(!is_string($body) || $body === ''){
			$this->log('GOP '.$cmd.' image failed: no response from bridge');
			return ['status' => 404, 'contentType' => 'text/plain; charset=utf-8', 'body' => ''];
		}
		$type = $this->detectImageType($body);
		if($type === null){
			$this->log('GOP '.$cmd.' image failed: bridge did not return an image');
			return ['status' => 404, 'contentType' => 'text/plain; charset=utf-8', 'body' => ''];
		}
		return ['status' => 200, 'contentType' => $type, 'body' => $body];
	}

	private function detectImageType(string $body): ?string {
		if(substr($body, 0, 8) === "\x89PNG\r\n\x1a\n") return 'image/png';
		if(substr($body, 0, 3) === "\xFF\xD8\xFF") return 'image/jpeg';
		if(substr($body, 0, 6) === 'GIF87a' || substr($body, 0, 6) === 'GIF89a') return 'image/gif';
		if(substr($body, 0, 2) === 'BM') return 'image/bmp';
		if(strlen($body) >= 12 && substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') return 'image/webp';
		$trim = ltrim($body, "\xEF\xBB\xBF \t\r\n");
		if(stripos($trim, '<svg') === 0 || (stripos($trim, '<?xml') === 0 && stripos($trim, '<svg') !== false)) return 'image/svg+xml';
		return null;
	}

	private function failureResult(string $cmd, string $data, int $rc): string {
		return $cmd === 'GWRBatch' ? $this->errorBatch($data, $rc) : $this->errorGip($rc);
	}

	private function errorGip(int $rc): string {
		return '<gip><version>1</version><rc>'.(int)$rc.'</rc></gip>';
	}

	private function okGip(): string {
		return $this->errorGip(200);
	}

	private function tokenGip(string $token): string {
		return '<gip><version>1</version><rc>200</rc><token>'.htmlspecialchars($token, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</token></gip>';
	}

	private function errorBatch(string $data, int $rc): string {
		$rc = (int)($rc ?: 502);
		$cmds = [];
		if(preg_match_all('#<gcmd>(.*?)</gcmd>#s', $data, $m)){
			foreach($m[1] as $cmd){
				$cmd = trim(html_entity_decode(strip_tags($cmd), ENT_QUOTES | ENT_XML1, 'UTF-8'));
				if($cmd !== '') $cmds[] = $cmd;
			}
		}
		if(!$cmds) $cmds[] = '';
		$out = '<gwrcmds>';
		foreach($cmds as $cmd){
			$out .= '<gwrcmd><gcmd>'.htmlspecialchars($cmd, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</gcmd>'
				.'<gdata><gip><version>1</version><rc>'.$rc.'</rc></gip></gdata></gwrcmd>';
		}
		return $out.'</gwrcmds>';
	}

	private function xmlResult(string $body, int $status = 200): array {
		return ['status' => $status, 'contentType' => self::CONTENT_XML, 'body' => $body];
	}

	private function isReadOnlyCommand(string $cmd): bool {
		return in_array($cmd, self::READ_ONLY_COMMANDS, true);
	}

	private function log(string $message): void {
		if($this->logger === null) return;
		try {
			call_user_func($this->logger, $message);
		}catch(Throwable $e){
			// Logging must never prevent an API response.
		}
	}
}
