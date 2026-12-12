<?php
declare(strict_types=1);
/**
 * System Information Dashboard. PHP 8.2+ (64-bit), Linux, no database,
 * no external assets (works on an offline LAN).
 * Optional env: SYSINFO_AUTH_USER + SYSINFO_AUTH_PASSWORD_HASH (Basic auth),
 * SYSINFO_DISK_PATHS (comma list), SYSINFO_EXCLUDE_INTERFACES (comma list
 * of name prefixes), SYSINFO_REFRESH_SECONDS (2-3600, default 5, 0=off).
 */
function sysinfoEnv(string $name): ?string {
    $v = getenv($name);
    if ($v === false || $v === '') { $v = $_SERVER[$name] ?? null; }
    return is_string($v) && $v !== '' ? $v : null;
}
function sysinfoReadFile(string $path): ?string {
    if (!is_readable($path)) { return null; }
    $c = @file_get_contents($path);
    return $c === false ? null : $c;
}
function sysinfoEscape(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function formatUptime(float $seconds): string {
    $seconds = max(0.0, $seconds);
    $days = (int)floor($seconds / 86400);
    $hours = (int)floor(fmod($seconds, 86400) / 3600);
    $minutes = (int)floor(fmod($seconds, 3600) / 60);
    $parts = [];
    if ($days > 0) { $parts[] = $days . ' day' . ($days > 1 ? 's' : ''); }
    if ($hours > 0) { $parts[] = $hours . ' hour' . ($hours > 1 ? 's' : ''); }
    if ($minutes > 0) { $parts[] = $minutes . ' minute' . ($minutes > 1 ? 's' : ''); }
    return $parts !== [] ? implode(', ', $parts) : 'Less than a minute';
}
function formatBytes(float|int|string $bytes): string {
    $units = ['B','KiB','MiB','GiB','TiB','PiB','EiB'];
    $value = max(0.0, (float)$bytes);
    $pow = $value > 0 ? (int)floor(log($value, 1024)) : 0;
    $pow = min($pow, count($units) - 1);
    $value /= 1024 ** $pow;
    return number_format($value, $pow === 0 ? 0 : 2) . ' ' . $units[$pow];
}
function parseOsRelease(string $contents): array {
    $result = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) { continue; }
        [$key, $value] = explode('=', $line, 2);
        $value = trim($value);
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = stripcslashes(substr($value, 1, -1));
        }
        $result[trim($key)] = $value;
    }
    return $result;
}
function parseCpuInfo(string $contents): array {
    $logical = 0; $model = null; $physical = []; $currentPhysical = '0';
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (!str_contains($line, ':')) { continue; }
        [$key, $value] = array_map('trim', explode(':', $line, 2));
        switch (strtolower($key)) {
            case 'processor': $logical++; break;
            case 'model name': case 'model': case 'hardware':
                if ($model === null && $value !== '') { $model = $value; } break;
            case 'physical id': $currentPhysical = $value; break;
            case 'core id': $physical[$currentPhysical . ':' . $value] = true; break;
        }
    }
    return ['model' => $model ?? 'Unknown', 'logical_cpus' => max(1, $logical),
        'physical_cores' => $physical !== [] ? count($physical) : null];
}
function parseMemInfo(string $contents): array {
    $fields = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (preg_match('/^(\w+):\s+(\d+)\s*kB/', $line, $m) === 1) {
            $fields[$m[1]] = (float)$m[2] * 1024.0;
        }
    }
    $total = $fields['MemTotal'] ?? 0.0;
    $available = $fields['MemAvailable'] ?? (($fields['MemFree'] ?? 0.0) + ($fields['Buffers'] ?? 0.0) + ($fields['Cached'] ?? 0.0));
    $available = min($available, $total);
    $used = max(0.0, $total - $available);
    return ['total' => $total, 'available' => $available, 'used' => $used,
        'usage_percent' => $total > 0 ? ($used / $total) * 100 : 0.0];
}
function parseCpuStat(string $contents): ?array {
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (preg_match('/^cpu\s+(.*)$/', $line, $m) === 1) {
            $values = array_map('floatval', preg_split('/\s+/', trim($m[1])) ?: []);
            if (count($values) < 4) { return null; }
            return ['total' => array_sum($values), 'idle' => ($values[3] ?? 0.0) + ($values[4] ?? 0.0)];
        }
    }
    return null;
}
function sysinfoExcludedInterfacePrefixes(): array {
    $prefixes = ['lo','docker','virbr','veth','br-','wg','tailscale','tun','tap','vnet'];
    $extra = sysinfoEnv('SYSINFO_EXCLUDE_INTERFACES');
    if ($extra !== null) {
        foreach (explode(',', $extra) as $p) { $p = trim($p); if ($p !== '') { $prefixes[] = $p; } }
    }
    return $prefixes;
}
function parseNetworkInfo(string $contents, ?array $excludePrefixes = null): array {
    $excludePrefixes ??= sysinfoExcludedInterfacePrefixes();
    $interfaces = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (!str_contains($line, ':')) { continue; }
        [$name, $stats] = explode(':', $line, 2);
        $name = trim($name);
        foreach ($excludePrefixes as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix)) { continue 2; }
        }
        $fields = preg_split('/\s+/', trim($stats)) ?: [];
        if (count($fields) >= 10 && ctype_digit($fields[0]) && ctype_digit($fields[8])) {
            // Strings: 64-bit counters exceed JS safe integers; client uses BigInt.
            $interfaces[$name] = ['rx_bytes' => $fields[0], 'tx_bytes' => $fields[8]];
        }
    }
    return $interfaces;
}
function sysinfoDiskPaths(): array {
    $configured = sysinfoEnv('SYSINFO_DISK_PATHS');
    if ($configured !== null) {
        $paths = array_values(array_filter(array_map('trim', explode(',', $configured))));
        return $paths !== [] ? $paths : ['/'];
    }
    $paths = ['/'];
    $mounts = sysinfoReadFile('/proc/mounts');
    if ($mounts !== null) {
        $realFs = ['ext2','ext3','ext4','xfs','btrfs','zfs','f2fs','vfat','exfat','ntfs','ntfs3'];
        $seen = [];
        foreach (preg_split('/\R/', $mounts) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) < 3 || !in_array($parts[2], $realFs, true)) { continue; }
            $mount = str_replace(['\\040','\\011','\\012','\\134'], [' ',"\t","\n",'\\'], $parts[1]);
            if (isset($seen[$parts[0]]) || in_array($mount, $paths, true)) { continue; }
            $seen[$parts[0]] = true; $paths[] = $mount;
        }
    }
    return $paths;
}
function sysinfoDiskInfo(array $paths): array {
    $disks = [];
    foreach ($paths as $path) {
        $total = @disk_total_space($path);
        $available = @disk_free_space($path);
        if ($total === false || $available === false || $total <= 0) { continue; }
        $used = max(0.0, $total - $available);
        // df Use%: used/(used+available), reserved blocks not counted as used.
        $percent = ($used + $available) > 0 ? ($used / ($used + $available)) * 100 : 0.0;
        $disks[] = ['path' => $path, 'total' => (float)$total, 'used' => $used,
            'available' => (float)$available, 'usage_percent' => $percent];
    }
    return $disks;
}
function getSystemInfo(): array {
    $info = [
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'generated_at_unix' => time(),
        'os' => php_uname('s') ?: 'Unknown', 'kernel' => php_uname('r') ?: 'Unknown',
        'hostname' => gethostname() ?: 'Unknown', 'distro' => 'Unknown', 'distro_version' => 'Unknown',
        'uptime' => 'Unknown', 'uptime_seconds' => 0.0, 'cpu_model' => 'Unknown',
        'logical_cpus' => 1, 'physical_cores' => null, 'cpu_times' => null,
        'load_average' => [0.0,0.0,0.0], 'load_per_cpu' => [0.0,0.0,0.0],
        'memory' => ['total'=>0.0,'available'=>0.0,'used'=>0.0,'usage_percent'=>0.0],
        'disks' => [], 'network' => [],
    ];
    $osRelease = sysinfoReadFile('/etc/os-release');
    if ($osRelease !== null) {
        $p = parseOsRelease($osRelease);
        $info['distro'] = $p['PRETTY_NAME'] ?? ($p['NAME'] ?? 'Unknown');
        $info['distro_version'] = $p['VERSION_ID'] ?? 'Unknown';
    }
    $uptime = sysinfoReadFile('/proc/uptime');
    if ($uptime !== null && preg_match('/^(\d+(?:\.\d+)?)/', trim($uptime), $m) === 1) {
        $info['uptime_seconds'] = (float)$m[1];
        $info['uptime'] = formatUptime($info['uptime_seconds']);
    }
    $cpuinfo = sysinfoReadFile('/proc/cpuinfo');
    if ($cpuinfo !== null) {
        $cpu = parseCpuInfo($cpuinfo);
        $info['cpu_model'] = $cpu['model'];
        $info['logical_cpus'] = $cpu['logical_cpus'];
        $info['physical_cores'] = $cpu['physical_cores'];
    }
    $stat = sysinfoReadFile('/proc/stat');
    if ($stat !== null) { $info['cpu_times'] = parseCpuStat($stat); }
    $load = sys_getloadavg();
    if (is_array($load) && count($load) >= 3) {
        $info['load_average'] = [(float)$load[0],(float)$load[1],(float)$load[2]];
    }
    $info['load_per_cpu'] = array_map(
        static fn (float $v): float => $v / max(1, $info['logical_cpus']), $info['load_average']);
    $meminfo = sysinfoReadFile('/proc/meminfo');
    if ($meminfo !== null) { $info['memory'] = parseMemInfo($meminfo); }
    $info['disks'] = sysinfoDiskInfo(sysinfoDiskPaths());
    $netDev = sysinfoReadFile('/proc/net/dev');
    if ($netDev !== null) { $info['network'] = parseNetworkInfo($netDev); }
    return $info;
}
function sysinfoStatus(float $percent): array {
    if ($percent > 80) { return ['critical','Critical']; }
    if ($percent > 60) { return ['warning','Warning']; }
    return ['safe','OK'];
}
function sysinfoSendSecurityHeaders(string $nonce): void {
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
}
function sysinfoRequireAuth(): bool {
    $user = sysinfoEnv('SYSINFO_AUTH_USER');
    $hash = sysinfoEnv('SYSINFO_AUTH_PASSWORD_HASH');
    if ($user === null || $hash === null) { return true; }
    $givenUser = $_SERVER['PHP_AUTH_USER'] ?? '';
    $givenPassword = $_SERVER['PHP_AUTH_PW'] ?? '';
    if (is_string($givenUser) && is_string($givenPassword)
        && hash_equals($user, $givenUser) && password_verify($givenPassword, $hash)) {
        return true;
    }
    header('WWW-Authenticate: Basic realm="System Information", charset="UTF-8"');
    http_response_code(401);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Authentication required.\n";
    return false;
}
function sysinfoRefreshSeconds(): int {
    $raw = sysinfoEnv('SYSINFO_REFRESH_SECONDS');
    if ($raw === null || !is_numeric($raw)) { return 5; }
    $seconds = (int)$raw;
    return $seconds === 0 ? 0 : max(2, min(3600, $seconds));
}
function sysinfoIcon(string $name): string {
    $paths = [
        'server' => 'M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM3 15a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM7 7h.01M7 17h.01',
        'info' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 11v5M12 8h.01',
        'cpu' => 'M7 7h10v10H7zM10 10h4v4h-4zM9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3',
        'memory' => 'M3 8h18v8H3zM7 8v8M12 8v8M17 8v8M6 16v3M12 16v3M18 16v3',
        'disk' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 12h.01',
        'network' => 'M12 3v6M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM5 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM7 16l3-2M17 16l-3-2',
        'moon' => 'M20 13A8 8 0 1 1 11 4a6.5 6.5 0 0 0 9 9z',
    ];
    $path = $paths[$name] ?? $paths['info'];
    return '<svg class="icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
}
function sysinfoRender(array $info, string $nonce): void {
    $memory = $info['memory'];
    [$memoryStatus, $memoryStatusLabel] = sysinfoStatus($memory['usage_percent']);
    $refresh = sysinfoRefreshSeconds();
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="System information dashboard for this Linux host">
<meta name="theme-color" content="#1f6fb2">
<title>System Information Dashboard</title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/css/style.css">
<script nonce="<?= sysinfoEscape($nonce) ?>">
(function(){var theme=null;try{var p=new URLSearchParams(location.search).get('theme');
if(p==='dark'||p==='light'){theme=p;localStorage.setItem('theme',theme);}
else{theme=localStorage.getItem('theme');}}catch(e){}
if(theme!=='dark'&&theme!=='light'){theme=window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}
document.documentElement.dataset.theme=theme;})();
</script>
<script src="assets/js/script.js" defer></script>
</head>
<body data-refresh-seconds="<?= $refresh ?>">
<div class="container-fluid">
<header class="header"><div class="header-content">
<div class="header-left">
<h1><?= sysinfoIcon('server') ?> System Information Dashboard</h1>
<p class="hostname" data-field="hostname"><?= sysinfoEscape($info['hostname']) ?></p>
</div>
<div class="header-right">
<button id="theme-toggle" class="theme-toggle" type="button" aria-pressed="false">
<?= sysinfoIcon('moon') ?><span id="theme-toggle-label">Dark Mode</span></button>
</div>
</div></header>
<main class="main-content">
<section class="section" aria-labelledby="overview-heading">
<h2 id="overview-heading"><?= sysinfoIcon('info') ?> System Overview</h2>
<div class="grid grid-4">
<div class="card info-card"><div class="card-label">Operating System</div>
<div class="card-value" data-field="distro"><?= sysinfoEscape($info['distro']) ?></div></div>
<div class="card info-card"><div class="card-label">Version</div>
<div class="card-value" data-field="distro_version"><?= sysinfoEscape($info['distro_version']) ?></div></div>
<div class="card info-card"><div class="card-label">Kernel</div>
<div class="card-value" data-field="kernel"><?= sysinfoEscape($info['kernel']) ?></div></div>
<div class="card info-card"><div class="card-label">Uptime</div>
<div class="card-value" data-field="uptime"><?= sysinfoEscape($info['uptime']) ?></div></div>
</div></section>

<section class="section" aria-labelledby="cpu-heading">
<h2 id="cpu-heading"><?= sysinfoIcon('cpu') ?> CPU Information</h2>
<div class="grid grid-2">
<div class="card"><div class="card-header">CPU Details</div><div class="card-body">
<div class="info-row"><span class="label">CPU Model:</span>
<span class="value" data-field="cpu_model"><?= sysinfoEscape($info['cpu_model']) ?></span></div>
<div class="info-row"><span class="label">Logical CPUs:</span>
<span class="value" data-field="logical_cpus"><?= (int)$info['logical_cpus'] ?></span></div>
<?php if ($info['physical_cores'] !== null): ?>
<div class="info-row"><span class="label">Physical Cores:</span>
<span class="value" data-field="physical_cores"><?= (int)$info['physical_cores'] ?></span></div>
<?php endif; ?>
<div class="info-row"><span class="label">CPU Usage:</span>
<span class="value" data-field="cpu_percent">—</span></div>
<?php foreach ([0=>'1m',1=>'5m',2=>'15m'] as $i=>$label): ?>
<div class="info-row"><span class="label">Load Average (<?= $label ?>):</span>
<span class="value"><span data-field="load_<?= $i ?>"><?= number_format($info['load_average'][$i],2) ?></span>
(<span data-field="load_per_cpu_<?= $i ?>"><?= number_format($info['load_per_cpu'][$i],2) ?></span> per CPU)</span></div>
<?php endforeach; ?>
</div></div>
<div class="card"><div class="card-header">Load per CPU</div><div class="card-body">
<div class="doughnut" data-doughnut="load" role="img" aria-label="Load average per CPU, 1 minute: <?= number_format($info['load_per_cpu'][0],2) ?>">
<span class="doughnut-value" data-field="load_per_cpu_0_text"><?= number_format($info['load_per_cpu'][0],2) ?></span></div>
<p class="chart-caption">1-minute load per logical CPU (1.00 = fully busy).</p>
</div></div>
</div></section>

<section class="section" aria-labelledby="memory-heading">
<h2 id="memory-heading"><?= sysinfoIcon('memory') ?> Memory Usage</h2>
<div class="grid grid-2">
<div class="card"><div class="card-header">Memory Details</div><div class="card-body">
<div class="info-row"><span class="label">Total Memory:</span>
<span class="value" data-field="memory_total"><?= sysinfoEscape(formatBytes($memory['total'])) ?></span></div>
<div class="info-row"><span class="label">Used Memory:</span>
<span class="value" data-field="memory_used"><?= sysinfoEscape(formatBytes($memory['used'])) ?></span></div>
<div class="info-row"><span class="label">Available Memory:</span>
<span class="value" data-field="memory_available"><?= sysinfoEscape(formatBytes($memory['available'])) ?></span></div>
<div class="info-row"><span class="label">Usage:</span>
<span class="value <?= $memoryStatus ?>" data-field="memory_percent"><?= number_format($memory['usage_percent'],1) ?>% (<?= $memoryStatusLabel ?>)</span></div>
</div></div>
<div class="card"><div class="card-header">Memory Usage</div><div class="card-body">
<progress class="usage-progress" data-progress="memory" max="100" value="<?= number_format($memory['usage_percent'],1,'.','') ?>" aria-label="Memory usage <?= number_format($memory['usage_percent'],1) ?> percent"></progress>
<div class="doughnut" data-doughnut="memory" role="img" aria-label="Memory used <?= number_format($memory['usage_percent'],1) ?> percent">
<span class="doughnut-value" data-field="memory_percent_text"><?= number_format($memory['usage_percent'],1) ?>%</span></div>
</div></div>
</div></section>

<section class="section" aria-labelledby="disk-heading">
<h2 id="disk-heading"><?= sysinfoIcon('disk') ?> Disk Usage</h2>
<div class="grid grid-auto" id="disk-container">
<?php if ($info['disks'] === []): ?><div class="card"><p>No disk information available.</p></div><?php endif; ?>
<?php foreach ($info['disks'] as $disk): [$status,$statusLabel] = sysinfoStatus($disk['usage_percent']); ?>
<div class="card"><div class="card-header"><?= sysinfoEscape($disk['path']) ?></div><div class="card-body">
<progress class="usage-progress" max="100" value="<?= number_format($disk['usage_percent'],1,'.','') ?>" aria-label="Disk <?= sysinfoEscape($disk['path']) ?> usage <?= number_format($disk['usage_percent'],1) ?> percent"></progress>
<div class="info-row"><span class="label">Total:</span><span class="value"><?= sysinfoEscape(formatBytes($disk['total'])) ?></span></div>
<div class="info-row"><span class="label">Used:</span><span class="value"><?= sysinfoEscape(formatBytes($disk['used'])) ?></span></div>
<div class="info-row"><span class="label">Available:</span><span class="value"><?= sysinfoEscape(formatBytes($disk['available'])) ?></span></div>
<div class="info-row"><span class="label">Usage:</span><span class="value <?= $status ?>"><?= number_format($disk['usage_percent'],1) ?>% (<?= $statusLabel ?>)</span></div>
</div></div>
<?php endforeach; ?>
</div></section>

<section class="section" aria-labelledby="network-heading">
<h2 id="network-heading"><?= sysinfoIcon('network') ?> Network Interfaces</h2>
<div class="grid grid-auto" id="network-container">
<?php if ($info['network'] === []): ?><div class="card"><p>No network interfaces found or permission denied.</p></div><?php endif; ?>
<?php foreach ($info['network'] as $interface=>$stats): ?>
<div class="card"><div class="card-header"><?= sysinfoEscape($interface) ?></div><div class="card-body">
<div class="info-row"><span class="label">Received:</span><span class="value"><?= sysinfoEscape(formatBytes($stats['rx_bytes'])) ?></span></div>
<div class="info-row"><span class="label">Transmitted:</span><span class="value"><?= sysinfoEscape(formatBytes($stats['tx_bytes'])) ?></span></div>
<div class="info-row"><span class="label">RX Rate:</span><span class="value">—</span></div>
<div class="info-row"><span class="label">TX Rate:</span><span class="value">—</span></div>
</div></div>
<?php endforeach; ?>
</div></section>

<section class="section footer-section">
<p class="last-updated">Data generated at <time id="last-updated" datetime="<?= sysinfoEscape($info['generated_at']) ?>"><?= sysinfoEscape($info['generated_at']) ?></time><?php if ($refresh > 0): ?> (refreshes every <?= $refresh ?>s with JavaScript)<?php endif; ?></p>
<p class="last-updated" id="refresh-status" role="status"></p>
</section>
</main>
</div>
</body>
</html>
<?php
}
function sysinfoMain(): void {
    $nonce = base64_encode(random_bytes(16));
    sysinfoSendSecurityHeaders($nonce);
    if (!sysinfoRequireAuth()) { return; }
    $info = getSystemInfo();
    if (($_GET['format'] ?? '') === 'json') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($info, JSON_UNESCAPED_SLASHES);
        return;
    }
    header('Content-Type: text/html; charset=UTF-8');
    sysinfoRender($info, $nonce);
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    sysinfoMain();
}
