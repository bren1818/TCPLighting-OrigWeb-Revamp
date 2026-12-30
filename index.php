<?php
require_once __DIR__ . '/include.php';

$indexIpFile = defined('BRIDGE_DISCOVERY_CACHE_FILE') ? BRIDGE_DISCOVERY_CACHE_FILE : __DIR__ . DIRECTORY_SEPARATOR . 'tcp.ip';
$indexTokenFile = __DIR__ . DIRECTORY_SEPARATOR . 'tcp.token';

if (!function_exists('indexIsBridgeIPv4')) {
	function indexIsBridgeIPv4($ip) {
		return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
	}
}

if (!function_exists('indexSaveBridgeTokenFile')) {
	function indexSaveBridgeTokenFile($file, $token) {
		$dir = dirname($file);
		$target = file_exists($file) ? $file : $dir;
		if (!is_writable($target)) {
			//Try to make the directory (and token file, if present) writable.
			@chmod($dir, 0777);
			if (file_exists($file)) {
				@chmod($file, 0666);
			}
			clearstatcache(true, $file);
			$target = file_exists($file) ? $file : $dir;
		}
		if (!is_writable($target)) {
			return false;
		}
		return @file_put_contents($file, trim($token) . PHP_EOL, LOCK_EX) !== false;
	}
}

$indexStoredIP = readLightingBridgeIPFile($indexIpFile);
$indexHasBridgeIP = indexIsBridgeIPv4($indexStoredIP);
$indexHasToken = (SCHEME === 'http') || trim((string)TOKEN) !== '';
$indexSetupStatus = '';
$indexSetupIP = $indexHasBridgeIP ? $indexStoredIP : '';
$indexSetupDetail = '';

if (!($indexHasBridgeIP && $indexHasToken)) {
	//Try to locate the bridge (writes tcp.ip when found) and obtain a token.
	$indexBridgeIP = getLightingBridgeIP();
	$indexStoredIP = readLightingBridgeIPFile($indexIpFile);
	$indexHasBridgeIP = indexIsBridgeIPv4($indexStoredIP);

	if ($indexBridgeIP === false) {
		$indexSetupStatus = 'bridge_not_found';
	} elseif (!$indexHasBridgeIP) {
		$indexSetupStatus = 'ip_not_saved';
		$indexSetupIP = $indexBridgeIP;
		$indexSetupDetail = 'The bridge was detected at ' . $indexBridgeIP . ', but tcp.ip could not be saved.';
	} elseif ($indexHasToken) {
		//Bridge IP was rediscovered and the existing token is available.
		$indexSetupStatus = '';
	} elseif (!defined('USE_TOKEN_FILE') || !USE_TOKEN_FILE) {
		$indexSetupStatus = 'token_not_configured';
		$indexSetupIP = $indexStoredIP;
	} else {
		$indexSetupIP = $indexStoredIP;
		$indexCredentials = array();
		if (defined('USER_EMAIL') && trim((string)USER_EMAIL) !== '') {
			$indexCredentials[] = array((string)USER_EMAIL, defined('USER_PASSWORD') ? (string)USER_PASSWORD : '');
		}
		$indexCredentials[] = array('admin', 'admin');

		$indexToken = null;
		$indexSeen = array();
		foreach ($indexCredentials as $indexPair) {
			$indexKey = $indexPair[0] . "\0" . $indexPair[1];
			if (isset($indexSeen[$indexKey])) {
				continue;
			}
			$indexSeen[$indexKey] = true;
			try {
				$indexCandidate = $bridge->login($indexPair[0], $indexPair[1]);
			} catch (Throwable $e) {
				$indexCandidate = null;
			}
			if (is_string($indexCandidate) && trim($indexCandidate) !== '') {
				$indexToken = trim($indexCandidate);
				break;
			}
		}

		if ($indexToken === null) {
			$indexSetupStatus = 'sync_required';
		} elseif (indexSaveBridgeTokenFile($indexTokenFile, $indexToken)) {
			header('Location: index.php', true, 302);
			exit;
		} else {
			$indexSetupStatus = 'token_not_saved';
			$indexSetupDetail = 'The bridge returned a token, but tcp.token could not be written.';
		}
	}
}

if ($indexSetupStatus !== '') {
	header('Content-Type: text/html; charset=utf-8');

	$indexHeading = 'Bridge setup required';
	$indexMessage = 'The TCP Lighting bridge is not ready yet.';
	$indexSteps = array();

	if ($indexSetupStatus === 'bridge_not_found') {
		$indexHeading = 'Bridge not found';
		$indexMessage = 'The TCP Lighting bridge could not be located on the local network.';
		$indexSteps = array(
			'Make sure the gateway is powered on and connected to the same network as this server.',
			'Press and release the SYNC button on the gateway.',
			'Refresh this page so the app can save tcp.ip and request a token.'
		);
	} elseif ($indexSetupStatus === 'sync_required') {
		$indexHeading = 'Press the SYNC button on the bridge';
		$indexMessage = 'The bridge was found, but it is not in sync mode so a token could not be obtained.';
		$indexSteps = array(
			'Press and release the SYNC button on the TCP Lighting gateway (see image below).',
			'Refresh this page while the bridge is in sync mode.',
			'The app will save tcp.ip and tcp.token, then open the lighting interface automatically.'
		);
	} elseif ($indexSetupStatus === 'ip_not_saved') {
		$indexHeading = 'Could not save tcp.ip';
		$indexMessage = $indexSetupDetail !== '' ? $indexSetupDetail : 'The bridge was found, but tcp.ip could not be saved.';
		$indexSteps = array(
			'Make the project folder writable by the web server.',
			'Refresh this page to try again.'
		);
	} elseif ($indexSetupStatus === 'token_not_saved') {
		$indexHeading = 'Could not save tcp.token';
		$indexMessage = $indexSetupDetail !== '' ? $indexSetupDetail : 'The bridge returned a token, but tcp.token could not be saved.';
		$indexSteps = array(
			'Make the project folder and tcp.token writable by the web server.',
			'Press the SYNC button on the gateway again if needed, then refresh this page.'
		);
	} elseif ($indexSetupStatus === 'token_not_configured') {
		$indexHeading = 'Bridge token is not configured';
		$indexMessage = 'USE_TOKEN_FILE is disabled, but no TOKEN is set in .env.';
		$indexSteps = array(
			'Set USE_TOKEN_FILE=1 to let the app save tcp.token automatically, or paste the bridge token into TOKEN in .env.',
			'Refresh this page after updating the configuration.'
		);
	}

	$indexImagePath = __DIR__ . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'syncgateway.png';
	$indexHasImage = is_file($indexImagePath);
	$indexIpLabel = $indexSetupIP !== '' ? $indexSetupIP : 'Not detected';
	$indexIpSaved = indexIsBridgeIPv4(readLightingBridgeIPFile($indexIpFile));
	$indexTokenSaved = trim((string)TOKEN) !== '';
	$indexShowImage = $indexHasImage && in_array($indexSetupStatus, array('sync_required', 'bridge_not_found'), true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1"/>
<meta http-equiv="cache-control" content="no-cache, no-store, must-revalidate"/>
<meta http-equiv="pragma" content="no-cache"/>
<meta http-equiv="expires" content="Thu, 01 Jan 1970 00:00:00 GMT"/>
<title>TCP Lighting - Bridge Sync</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:Helvetica,Arial,sans-serif;font-size:14px;color:#333;background:linear-gradient(#e8eaed,#cfd3d8);}
.card{max-width:700px;width:100%;background:#fff;border:1px solid #aaa;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.18);padding:28px 32px;}
h1{margin:0 0 8px;font-size:22px;color:#222}
.lead{margin:0 0 18px;line-height:1.5}
.status{background:#f5f6f7;border:1px solid #ddd;border-radius:4px;padding:12px 14px;margin-bottom:18px;}
.status div{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:4px 0;}
.status span{color:#666}
.status strong{font-family:Consolas,monospace;font-size:13px}
.status em{font-style:normal;font-weight:bold;font-size:12px;white-space:nowrap}
.status em.ok{color:#1f7a1f}
.status em.pending{color:#b35c00}
ol{margin:0 0 18px;padding-left:22px;line-height:1.6}
li{margin:4px 0}
figure{margin:0 0 18px;text-align:center}
figure img{max-width:100%;height:auto;border:1px solid #ccc;border-radius:4px}
figcaption{margin-top:6px;color:#666;font-size:12px}
button{background:#444;color:#fff;border:0;border-radius:4px;padding:9px 22px;font-size:14px;cursor:pointer}
button:hover{background:#222}
code{background:#f0f0f0;padding:1px 5px;border-radius:3px;font-size:12px}
</style>
</head>
<body>
<main class="card">
	<h1><?php echo htmlspecialchars($indexHeading, ENT_QUOTES, 'UTF-8'); ?></h1>
	<p class="lead"><?php echo htmlspecialchars($indexMessage, ENT_QUOTES, 'UTF-8'); ?></p>
	<div class="status">
		<div><span>Bridge IP</span><strong><?php echo htmlspecialchars($indexIpLabel, ENT_QUOTES, 'UTF-8'); ?></strong><em class="<?php echo $indexIpSaved ? 'ok' : 'pending'; ?>"><?php echo $indexIpSaved ? 'tcp.ip saved' : 'tcp.ip not saved'; ?></em></div>
		<div><span>Bridge token</span><em class="<?php echo $indexTokenSaved ? 'ok' : 'pending'; ?>"><?php echo $indexTokenSaved ? 'tcp.token saved' : 'tcp.token not saved'; ?></em></div>
	</div>
	<ol>
		<?php foreach ($indexSteps as $indexStep) { ?>
		<li><?php echo htmlspecialchars($indexStep, ENT_QUOTES, 'UTF-8'); ?></li>
		<?php } ?>
	</ol>
	<?php if ($indexShowImage) { ?>
	<figure>
		<img src="img/syncgateway.png" alt="SYNC button on the TCP Lighting gateway"/>
		<figcaption>Press the SYNC button on the gateway, then refresh this page.</figcaption>
	</figure>
	<?php } ?>
	<form method="get" action="index.php">
		<button type="submit">Refresh</button>
	</form>
</main>
</body>
</html>
<?php
	exit;
}
?><!DOCTYPE HTML> <!--[if lt IE 7]><html class="no-js lt-ie9 lt-ie8 lt-ie7" lang="en"><![endif]--> <!--[if IE 7]><html class="no-js lt-ie9 lt-ie8" lang="en"><![endif]--> <!--[if IE 8]><html class="no-js lt-ie9" lang="en"><![endif]--> <!--[if gt IE 8]><!--><html class="no-js" lang="en"><!--<![endif]--> <head> <meta charset="utf-8"> <meta http-equiv="content-script-type" content="application/javascript"/> <!--[if IE]><meta http-equiv="content-script-type" content="text/javascript"/><![endif--> <meta http-equiv="content-style-type" content="text/css"/> <meta http-equiv="cache-control" content="no-cache, no-store, must-revalidate"/> <meta http-equiv="pragma" content="no-cache"/> <meta http-equiv="expires" content="Thu, 01 Jan 1970 00:00:00 GMT"/> <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1"> <meta http-equiv="x-dns-prefetch-control" content="off"/> <meta name="viewport" content="width=1000,initial-scale=1"/> <meta http-equiv="imagetoolbar" content="false"/> <link rel="shortcut icon" href="favicon.ico" type="image/x-icon"/> <link rel="apple-touch-icon" href="favicon.ico" type="image/x-icon"/> <title>TCP</title> <link rel="stylesheet" href="css/standard/core.css?v=20261230"/> <link rel="stylesheet" href="css/standard/style.css?v=20261230"/> <script src="js/core.js?v=20261230"></script> <!--[if IE]><script src="js/ie.js"></script><![endif--> </head> <body class="gradient-bg"> <!--[if lt IE 7]><p class=chromeframe>Your browser is <em>ancient!</em> <a href="http://browsehappy.com/">Upgrade to a different browser</a> or <a href="http://www.google.com/chromeframe/?redirect=true">install Google Chrome Frame</a> to experience this site.</p><![endif]--> <header id="header"> <div class="wrapper clearfix"> <a href="index.php" class="logo"></a> </div> </header> <div id="container" class="gradient-bg"> <div class="content-wrapper clearfix"> <article id="content"></article> <aside id="shortcut"></aside> </div> </div> <footer id="footer" class="gradient-bg"></footer> <script src="js/lib.js?v=20261230"></script><script src="js/default.js?v=20261230"></script> <script>jQuery(function($){$.Controller("Common");$.Controller("Login")});</script> <div id="noscript" class="gradient-bg"> <div class="gradient-gwg rounded drop-shadow"> <a name="overview" href="index.php" class="logo"></a> <p>Opps, you have not enable run JavaScript option in your browser. Without JavaScript running, this website cannot run.</p> <p>Refresh the page after you have enable run JavaScript option.</p> </div> </div> </body> </html>