<?php
declare(strict_types=1);
// Parser unit tests: php tests/run.php (exit 1 on failure).
require dirname(__DIR__) . '/index.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? "ok" : "FAIL") . " - $name\n";
    if (!$ok) { $failures++; }
}

// os-release manual parsing (quotes, comments, special chars)
$os = parseOsRelease("PRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nVERSION_ID=\"12\"\n# comment\nNAME=Debian\n");
check('os-release PRETTY_NAME', $os['PRETTY_NAME'] === 'Debian GNU/Linux 12 (bookworm)');
check('os-release VERSION_ID', $os['VERSION_ID'] === '12');
check('os-release empty', parseOsRelease('') === []);

// x86 cpuinfo with hyperthreading
$x86 = "processor\t: 0\nmodel name\t: Intel(R) Core(TM) i7\nphysical id\t: 0\ncore id\t\t: 0\n\n"
     . "processor\t: 1\nmodel name\t: Intel(R) Core(TM) i7\nphysical id\t: 0\ncore id\t\t: 0\n\n"
     . "processor\t: 2\nmodel name\t: Intel(R) Core(TM) i7\nphysical id\t: 0\ncore id\t\t: 1\n";
$cpu = parseCpuInfo($x86);
check('x86 model', str_contains($cpu['model'], 'i7'));
check('x86 logical', $cpu['logical_cpus'] === 3);
check('x86 physical cores', $cpu['physical_cores'] === 2);

// ARM / Raspberry Pi cpuinfo (no "model name")
$arm = "processor\t: 0\nCPU part\t: 0xd08\n\nprocessor\t: 1\nCPU part\t: 0xd08\n\n"
     . "Hardware\t: BCM2835\nModel\t\t: Raspberry Pi Zero 2 W Rev 1.0\n";
$cpu = parseCpuInfo($arm);
check('ARM model', $cpu['model'] === 'BCM2835' || str_contains($cpu['model'], 'Raspberry Pi'));
check('ARM logical', $cpu['logical_cpus'] === 2);
check('cpuinfo empty defaults', parseCpuInfo('')['model'] === 'Unknown');

// Memory with and without MemAvailable
$mem = parseMemInfo("MemTotal:       16384000 kB\nMemFree:         1024000 kB\nMemAvailable:    8192000 kB\nBuffers:          512000 kB\nCached:          2048000 kB\n");
check('mem total', $mem['total'] === 16384000 * 1024.0);
check('mem used', $mem['used'] === $mem['total'] - $mem['available']);
$memOld = parseMemInfo("MemTotal: 1000000 kB\nMemFree: 100000 kB\nBuffers: 50000 kB\nCached: 150000 kB\n");
check('mem fallback available', $memOld['available'] === 300000 * 1024.0);
check('mem empty safe', parseMemInfo('')['usage_percent'] === 0.0);

// Network filtering + numeric string counters
$net = "Inter-|   Receive                                                |  Transmit\n"
     . " face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets\n"
     . "    lo: 1000 10 0 0 0 0 0 0 1000 10 0 0 0 0 0 0\n"
     . "  eth0: 5000000 100 0 0 0 0 0 0 3000000 90 0 0 0 0 0 0\n"
     . " veth123: 999 1 0 0 0 0 0 0 999 1 0 0 0 0 0 0\n"
     . "tailscale0: 888 1 0 0 0 0 0 0 888 1 0 0 0 0 0 0\n"
     . "  wg0: 777 1 0 0 0 0 0 0 777 1 0 0 0 0 0 0\n";
$interfaces = parseNetworkInfo($net);
check('net keeps eth0', isset($interfaces['eth0']) && $interfaces['eth0']['rx_bytes'] === '5000000');
check('net filters virtual', count($interfaces) === 1);
check('net empty safe', parseNetworkInfo('') === []);

// CPU stat
$stat = parseCpuStat("cpu  100 0 100 800 50 0 0 0 0 0\ncpu0 50 0 50 400 25 0 0 0 0 0\n");
check('cpu stat total/idle', $stat !== null && $stat['total'] === 1050.0 && $stat['idle'] === 850.0);
check('cpu stat empty', parseCpuStat('') === null);

// Formatting
check('formatBytes KiB', formatBytes(1536) === '1.50 KiB');
check('formatBytes PiB', str_ends_with(formatBytes(2 * 1024 ** 5), 'PiB'));
check('formatBytes zero', formatBytes(0) === '0 B');
check('formatUptime', formatUptime(90061) === '1 day, 1 hour, 1 minute');
check('formatUptime small', formatUptime(30) === 'Less than a minute');

// Whole-system smoke: every key present with safe types
$info = getSystemInfo();
foreach (['hostname','distro','kernel','uptime','cpu_model','logical_cpus','load_average','load_per_cpu','memory','disks','network'] as $key) {
    check("getSystemInfo has $key", array_key_exists($key, $info));
}

echo $failures === 0 ? "All tests passed\n" : "$failures test(s) failed\n";
exit($failures === 0 ? 0 : 1);
