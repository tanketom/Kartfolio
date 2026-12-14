#!/usr/bin/env php
<?php
/**
 * Make the site's VAPID key pair for push notifications and save it in
 * private/config/config.php (gitignored, survives a deploy).
 *
 *   php bin/vapid_keys.php --subject=https://your.league.site     make the keys
 *   php bin/vapid_keys.php --show                                 the public key, and whether they are set
 *
 * Run it ON THE HOST, once: the private key is made there and never travels.
 * The subject is how a push service can reach the site's owner: an https URL
 * (the site) or a mailto: address.
 *
 * Replacing the keys later orphans every subscription (each browser subscribed
 * against the old public key), so an existing pair is kept unless --force.
 * Honours KARTFOLIO_CONFIG like the app does.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../private/includes/webpush.php';

$args = array_slice($argv, 1);
$opt = [];
foreach ($args as $a) if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
$path = getenv('KARTFOLIO_CONFIG') ?: __DIR__ . '/../private/config/config.php';
$cfg = is_file($path) ? (array)(require $path) : [];
$have = !empty($cfg['vapid_public']) && !empty($cfg['vapid_private']);

if (isset($opt['show'])) {
    echo $have ? "public key: {$cfg['vapid_public']}\nsubject:    " . ($cfg['vapid_subject'] ?? '(not set)') . "\n" : "No VAPID keys in $path yet.\n";
    exit(0);
}
$subject = (string)($opt['subject'] ?? '');
if (!preg_match('#^(https://[^\s]+|mailto:[^\s@]+@[^\s@]+)$#', $subject)) {
    fwrite(STDERR, "Give --subject=https://your.site or --subject=mailto:you@example.org\n");
    exit(2);
}
if ($have && !isset($opt['force'])) {
    fwrite(STDERR, "VAPID keys are already set. Replacing them turns off notifications for everyone who subscribed; add --force if that is what you want.\n");
    exit(1);
}
if (!is_file($path)) { fwrite(STDERR, "No config at $path. Set up config.php first (bin/set_api_key.php creates it).\n"); exit(1); }

$kp = pushNewKeyPair();
$values = ['vapid_public' => b64u($kp['public']), 'vapid_private' => b64u($kp['d']), 'vapid_subject' => $subject];
$src = (string)file_get_contents($path);
foreach ($values as $k => $v) {
    $line = "    '{$k}' => '" . str_replace(['\\', "'"], ['\\\\', "\\'"], $v) . "',   // bin/vapid_keys.php";
    $pattern = "/^[ \\t]*'" . preg_quote($k, '/') . "'\\s*=>[^\\n]*$/m";
    if (preg_match($pattern, $src)) $src = preg_replace_callback($pattern, fn() => $line, $src, 1);
    else {
        $pos = strrpos($src, '];');
        if ($pos === false) { fwrite(STDERR, "$path does not look like a returned array; nothing changed.\n"); exit(1); }
        $src = substr($src, 0, $pos) . $line . "\n" . substr($src, $pos);
    }
}
$tmp = $path . '.tmp-' . getmypid();
file_put_contents($tmp, $src);
try { $check = (array)(include $tmp); } catch (Throwable $e) { @unlink($tmp); fwrite(STDERR, "The edited config would not parse; nothing changed.\n"); exit(1); }
foreach ($values as $k => $v) if (($check[$k] ?? null) !== $v) { @unlink($tmp); fwrite(STDERR, "The edited config did not read $k back; nothing changed.\n"); exit(1); }
@chmod($tmp, fileperms($path) & 0777);
if (!rename($tmp, $path)) { @unlink($tmp); fwrite(STDERR, "Could not replace $path\n"); exit(1); }
echo "VAPID keys saved to " . realpath($path) . ".\npublic key: {$values['vapid_public']}\nNotifications can now be turned on at /notifications.\n";
