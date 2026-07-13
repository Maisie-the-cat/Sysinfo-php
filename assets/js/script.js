// Theme Management
function applyTheme(theme) {
    const normalizedTheme = theme === 'dark' ? 'dark' : 'light';

    document.body.classList.remove('light-theme', 'dark-theme');
    document.body.classList.add(`${normalizedTheme}-theme`);
    localStorage.setItem('theme', normalizedTheme);
    updateThemeButton(normalizedTheme);
}

function toggleTheme() {
    const currentTheme = document.body.classList.contains('dark-theme') ? 'dark' : 'light';
    const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
    applyTheme(newTheme);
}

function updateThemeButton(theme) {
    const button = document.getElementById('theme-toggle');
    if (!button) {
        return;
    }

    if (theme === 'dark') {
        button.innerHTML = '<i class="fas fa-sun"></i> Light Mode';
    } else {
        button.innerHTML = '<i class="fas fa-moon"></i> Dark Mode';
    }
}

// Initialize theme on page load
document.addEventListener('DOMContentLoaded', function() {
    const savedTheme = localStorage.getItem('theme');
    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
    const theme = savedTheme || (prefersDark ? 'dark' : 'light');

    applyTheme(theme);
});

// Auto-refresh system information (optional)
function autoRefresh(interval = 30000) {
    setInterval(function() {
        location.reload();
    }, interval);
}

// Uncomment to enable auto-refresh every 30 seconds
// autoRefresh(30000);

// Update last updated time dynamically
setInterval(function() {
    const lastUpdated = document.getElementById('last-updated');
    if (lastUpdated) {
        const now = new Date();
        lastUpdated.textContent = now.toLocaleString();
    }
}, 1000);