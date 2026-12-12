'use strict';

// Theme: single mechanism (localStorage + OS preference). The inline
// head script sets data-theme before first paint; this only wires the toggle.
function currentTheme() {
    return document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light';
}
function updateThemeButton() {
    var button = document.getElementById('theme-toggle');
    var label = document.getElementById('theme-toggle-label');
    if (!button || !label) { return; }
    var dark = currentTheme() === 'dark';
    button.setAttribute('aria-pressed', dark ? 'true' : 'false');
    label.textContent = dark ? 'Light Mode' : 'Dark Mode';
}
function toggleTheme() {
    var next = currentTheme() === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('theme', next); } catch (e) { /* ignore */ }
    updateThemeButton();
}

function formatBytes(bytes) {
    var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
    var value = Math.max(0, Number(bytes) || 0);
    var pow = value > 0 ? Math.floor(Math.log(value) / Math.log(1024)) : 0;
    pow = Math.min(pow, units.length - 1);
    return (value / Math.pow(1024, pow)).toFixed(pow === 0 ? 0 : 2) + ' ' + units[pow];
}
function statusFor(percent) {
    if (percent > 80) { return ['critical', 'Critical']; }
    if (percent > 60) { return ['warning', 'Warning']; }
    return ['safe', 'OK'];
}
function setField(name, text) {
    document.querySelectorAll('[data-field="' + name + '"]').forEach(function (el) {
        el.textContent = text;
    });
}
function setDoughnut(name, fraction, label) {
    var el = document.querySelector('[data-doughnut="' + name + '"]');
    if (!el) { return; }
    var pct = Math.max(0, Math.min(100, fraction * 100));
    el.style.setProperty('--percent', pct.toFixed(1));
    if (label) { el.setAttribute('aria-label', label); }
}
function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) { node.className = className; }
    if (text !== undefined) { node.textContent = text; }
    return node;
}
function infoRow(label, value, valueClass) {
    var row = el('div', 'info-row');
    row.appendChild(el('span', 'label', label));
    row.appendChild(el('span', 'value' + (valueClass ? ' ' + valueClass : ''), value));
    return row;
}

var previous = null; // {unix, cpuTimes, network}

function renderDisks(disks) {
    var container = document.getElementById('disk-container');
    if (!container) { return; }
    container.textContent = '';
    if (!disks || disks.length === 0) {
        var empty = el('div', 'card');
        empty.appendChild(el('p', '', 'No disk information available.'));
        container.appendChild(empty);
        return;
    }
    disks.forEach(function (disk) {
        var status = statusFor(disk.usage_percent);
        var card = el('div', 'card');
        card.appendChild(el('div', 'card-header', disk.path));
        var body = el('div', 'card-body');
        var progress = el('progress', 'usage-progress');
        progress.max = 100;
        progress.value = disk.usage_percent;
        progress.setAttribute('aria-label',
            'Disk ' + disk.path + ' usage ' + disk.usage_percent.toFixed(1) + ' percent');
        body.appendChild(progress);
        body.appendChild(infoRow('Total:', formatBytes(disk.total)));
        body.appendChild(infoRow('Used:', formatBytes(disk.used)));
        body.appendChild(infoRow('Available:', formatBytes(disk.available)));
        body.appendChild(infoRow('Usage:',
            disk.usage_percent.toFixed(1) + '% (' + status[1] + ')', status[0]));
        card.appendChild(body);
        container.appendChild(card);
    });
}

function renderNetwork(network, rates) {
    var container = document.getElementById('network-container');
    if (!container) { return; }
    container.textContent = '';
    var names = Object.keys(network || {});
    if (names.length === 0) {
        var empty = el('div', 'card');
        empty.appendChild(el('p', '', 'No network interfaces found or permission denied.'));
        container.appendChild(empty);
        return;
    }
    names.forEach(function (name) {
        var stats = network[name];
        var rate = rates[name] || {};
        var card = el('div', 'card');
        card.appendChild(el('div', 'card-header', name));
        var body = el('div', 'card-body');
        body.appendChild(infoRow('Received:', formatBytes(stats.rx_bytes)));
        body.appendChild(infoRow('Transmitted:', formatBytes(stats.tx_bytes)));
        body.appendChild(infoRow('RX Rate:',
            rate.rx === undefined ? '—' : formatBytes(rate.rx) + '/s'));
        body.appendChild(infoRow('TX Rate:',
            rate.tx === undefined ? '—' : formatBytes(rate.tx) + '/s'));
        card.appendChild(body);
        container.appendChild(card);
    });
}

function applyData(data) {
    var rates = {};
    var cpuPercent = null;
    if (previous && data.generated_at_unix > previous.unix) {
        var elapsed = data.generated_at_unix - previous.unix;
        if (previous.cpuTimes && data.cpu_times) {
            var totalDelta = data.cpu_times.total - previous.cpuTimes.total;
            var idleDelta = data.cpu_times.idle - previous.cpuTimes.idle;
            if (totalDelta > 0) {
                cpuPercent = Math.max(0, Math.min(100, (1 - idleDelta / totalDelta) * 100));
            }
        }
        Object.keys(data.network || {}).forEach(function (name) {
            var before = previous.network[name];
            if (!before) { return; }
            try {
                rates[name] = {
                    rx: Number(BigInt(data.network[name].rx_bytes) - BigInt(before.rx_bytes)) / elapsed,
                    tx: Number(BigInt(data.network[name].tx_bytes) - BigInt(before.tx_bytes)) / elapsed
                };
            } catch (e) { /* counter reset */ }
        });
    }
    previous = {
        unix: data.generated_at_unix,
        cpuTimes: data.cpu_times,
        network: data.network || {}
    };

    setField('hostname', data.hostname);
    setField('distro', data.distro);
    setField('distro_version', data.distro_version);
    setField('kernel', data.kernel);
    setField('uptime', data.uptime);
    setField('cpu_model', data.cpu_model);
    setField('logical_cpus', String(data.logical_cpus));
    if (data.physical_cores !== null && data.physical_cores !== undefined) {
        setField('physical_cores', String(data.physical_cores));
    }
    setField('cpu_percent', cpuPercent === null ? '—' : cpuPercent.toFixed(1) + '%');
    for (var i = 0; i < 3; i++) {
        setField('load_' + i, data.load_average[i].toFixed(2));
        setField('load_per_cpu_' + i, data.load_per_cpu[i].toFixed(2));
    }
    setField('load_per_cpu_0_text', data.load_per_cpu[0].toFixed(2));
    setDoughnut('load', data.load_per_cpu[0],
        'Load average per CPU, 1 minute: ' + data.load_per_cpu[0].toFixed(2));

    var memory = data.memory;
    var status = statusFor(memory.usage_percent);
    setField('memory_total', formatBytes(memory.total));
    setField('memory_used', formatBytes(memory.used));
    setField('memory_available', formatBytes(memory.available));
    setField('memory_percent', memory.usage_percent.toFixed(1) + '% (' + status[1] + ')');
    setField('memory_percent_text', memory.usage_percent.toFixed(1) + '%');
    document.querySelectorAll('[data-field="memory_percent"]').forEach(function (node) {
        node.className = 'value ' + status[0];
    });
    var progress = document.querySelector('[data-progress="memory"]');
    if (progress) {
        progress.value = memory.usage_percent;
        progress.setAttribute('aria-label',
            'Memory usage ' + memory.usage_percent.toFixed(1) + ' percent');
    }
    setDoughnut('memory', memory.usage_percent / 100,
        'Memory used ' + memory.usage_percent.toFixed(1) + ' percent');

    renderDisks(data.disks);
    renderNetwork(data.network, rates);

    var updated = document.getElementById('last-updated');
    if (updated) {
        updated.textContent = data.generated_at;
        updated.setAttribute('datetime', data.generated_at);
    }
}

function refresh() {
    if (document.hidden) { return Promise.resolve(); }
    return fetch('index.php?format=json', { headers: { 'Accept': 'application/json' } })
        .then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        })
        .then(function (data) {
            applyData(data);
            var status = document.getElementById('refresh-status');
            if (status) { status.textContent = ''; }
        })
        .catch(function () {
            var status = document.getElementById('refresh-status');
            if (status) { status.textContent = 'Live refresh failed; showing last loaded data.'; }
        });
}

document.addEventListener('DOMContentLoaded', function () {
    updateThemeButton();
    var button = document.getElementById('theme-toggle');
    if (button) { button.addEventListener('click', toggleTheme); }

    // Seed doughnuts from server-rendered values, then start live refresh.
    var memoryText = document.querySelector('[data-field="memory_percent_text"]');
    if (memoryText) { setDoughnut('memory', Number.parseFloat(memoryText.textContent) / 100); }
    var loadText = document.querySelector('[data-field="load_per_cpu_0_text"]');
    if (loadText) { setDoughnut('load', Number.parseFloat(loadText.textContent)); }

    var seconds = Number.parseInt(document.body.dataset.refreshSeconds || '5', 10);
    if (seconds > 0) {
        void refresh();
        setInterval(refresh, seconds * 1000);
    }
});
