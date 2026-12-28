<?php
// Cuenta Cindy (Clerk): validación del token de sesión en el servidor, sin librerías.
// El token es un JWT RS256 firmado por Clerk; la clave pública sale del JWKS de la instancia.

// Clave publicable de Clerk (es pública, no es secreta). Vacía = sin botón de cuenta Cindy.
// Instancia Development "Cindy". Al pasar a Production cambia a pk_live_...
const CLERK_PUBLISHABLE_KEY = 'pk_test_bmljZS1hcmFjaG5pZC04ODY0LmNsZXJrLmFjY291bnRzLmRldiQ';
// Orígenes desde los que se acepta el token (claim azp).
const CLERK_ORIGENES = ['https://panel.bagsstore.com.ar', 'http://localhost:8082'];

function b64url_decode(string $s): string {
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    if ($r === false) throw new RuntimeException('base64 inválido');
    return $r;
}

// Dominio de la Frontend API de Clerk: viene codificado en la clave publicable ("host$").
function clerk_host(): string {
    if (!preg_match('/^pk_(test|live)_(.+)$/', CLERK_PUBLISHABLE_KEY, $m)) return '';
    $h = rtrim(base64_decode($m[2]) ?: '', '$');
    return preg_match('/^[a-z0-9.-]+$/i', $h) ? $h : '';
}

// Clave pública RSA en PEM a partir de n y e del JWK (DER armado a mano).
function jwk_to_pem(array $jwk): string {
    $len = function (int $n): string {
        if ($n < 0x80) return chr($n);
        $b = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($b)) . $b;
    };
    $int = function (string $x) use ($len): string {
        if (ord($x[0]) > 0x7f) $x = "\0" . $x; // entero positivo
        return "\x02" . $len(strlen($x)) . $x;
    };
    $rsa = $int(b64url_decode($jwk['n'])) . $int(b64url_decode($jwk['e']));
    $rsa = "\x30" . $len(strlen($rsa)) . $rsa;
    $bits = "\x03" . $len(strlen($rsa) + 1) . "\0" . $rsa;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"; // rsaEncryption + NULL
    $spki = "\x30" . $len(strlen($alg . $bits)) . $alg . $bits;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// Valida firma, vencimiento, emisor y origen. Devuelve los claims o lanza RuntimeException.
function clerk_verificar(string $jwt, array $jwks, string $iss, array $origenes, ?int $ahora = null): array {
    $ahora = $ahora ?? time();
    $p = explode('.', $jwt);
    if (count($p) !== 3) throw new RuntimeException('token mal formado');
    $h = json_decode(b64url_decode($p[0]), true);
    $c = json_decode(b64url_decode($p[1]), true);
    if (!is_array($h) || !is_array($c)) throw new RuntimeException('token mal formado');
    if (($h['alg'] ?? '') !== 'RS256') throw new RuntimeException('algoritmo no permitido');
    $jwk = null;
    foreach ($jwks['keys'] ?? [] as $k) if (($k['kid'] ?? '') === ($h['kid'] ?? null) && ($k['kty'] ?? '') === 'RSA') $jwk = $k;
    if (!$jwk) throw new RuntimeException('clave desconocida');
    $ok = openssl_verify($p[0] . '.' . $p[1], b64url_decode($p[2]), jwk_to_pem($jwk), OPENSSL_ALGO_SHA256);
    if ($ok !== 1) throw new RuntimeException('firma inválida');
    $margen = 30; // segundos de diferencia de reloj tolerados
    if (!isset($c['exp']) || $ahora > (int)$c['exp'] + $margen) throw new RuntimeException('token vencido');
    if (isset($c['nbf']) && $ahora + $margen < (int)$c['nbf']) throw new RuntimeException('token todavía no válido');
    if (($c['iss'] ?? '') !== $iss) throw new RuntimeException('emisor incorrecto');
    if (isset($c['azp']) && !in_array($c['azp'], $origenes, true)) throw new RuntimeException('origen no permitido: ' . $c['azp']);
    if (empty($c['sub']) || !is_string($c['sub'])) throw new RuntimeException('token sin usuario');
    return $c;
}

// JWKS de Clerk con caché en data/ (6 h). $forzar vuelve a pedirlo (rotación de claves),
// como mucho una vez cada 5 minutos.
function clerk_jwks(bool $forzar = false): array {
    $f = __DIR__ . '/data/clerk-jwks.json';
    $edad = is_file($f) ? time() - filemtime($f) : PHP_INT_MAX;
    if ($edad < ($forzar ? 300 : 21600)) {
        $j = json_decode((string)file_get_contents($f), true);
        if (is_array($j) && !empty($j['keys'])) return $j;
    }
    $url = 'https://' . clerk_host() . '/.well-known/jwks.json';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200) $raw = false;
    } else {
        $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 8]]));
    }
    $j = $raw ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['keys'])) {
        if (is_file($f)) { $v = json_decode((string)file_get_contents($f), true); if (is_array($v) && !empty($v['keys'])) return $v; }
        throw new RuntimeException('no se pudo obtener el JWKS de Clerk');
    }
    @file_put_contents($f, json_encode($j), LOCK_EX);
    return $j;
}

// Valida un token de la cuenta Cindy contra la instancia configurada.
function clerk_validar_token(string $jwt): array {
    $host = clerk_host();
    if ($host === '') throw new RuntimeException('cuenta Cindy no configurada');
    $iss = 'https://' . $host;
    try {
        return clerk_verificar($jwt, clerk_jwks(), $iss, CLERK_ORIGENES);
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'clave desconocida') throw $e;
        return clerk_verificar($jwt, clerk_jwks(true), $iss, CLERK_ORIGENES);
    }
}
