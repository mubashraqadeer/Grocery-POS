// Common JavaScript functions for Mobile Shop POS

// Initialize tooltips
document.addEventListener('DOMContentLoaded', function() {
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
});

// Auto-hide alerts after 5 seconds
setTimeout(function() {
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        const bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);

// Print invoice
function printInvoice(invoiceId) {
    const printWindow = window.open('', '_blank');
    printWindow.document.write('<html><head><title>Print Invoice</title>');
    printWindow.document.write('<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">');
    printWindow.document.write('<style>@media print { .no-print { display: none !important; } }</style>');
    printWindow.document.write('</head><body>');
    printWindow.document.write(document.getElementById(invoiceId).innerHTML);
    printWindow.document.write('</body></html>');
    printWindow.document.close();
    printWindow.print();
}

// Calculate profit margin
function calculateProfit(purchase, sale) {
    if (purchase <= 0) return 0;
    return ((sale - purchase) / purchase) * 100;
}

// Format currency
function formatCurrency(amount) {
    return '₹' + parseFloat(amount).toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

// Validate IMEI
function validateIMEI(imei) {
    if (!imei) return false;
    imei = imei.toString().trim();
    
    // Check length (15 digits for normal IMEI, 16 for IMEISV)
    if (imei.length !== 15 && imei.length !== 16) {
        return false;
    }
    
    // Check if all characters are digits
    if (!/^\d+$/.test(imei)) {
        return false;
    }
    
    return true;
}

// Auto-calculate totals in POS
function calculatePOS() {
    // This function would be implemented in pos.php specifically
    console.log('POS calculation triggered');
}

// Search functionality
function searchTable(tableId, inputId) {
    const input = document.getElementById(inputId);
    const filter = input.value.toUpperCase();
    const table = document.getElementById(tableId);
    const tr = table.getElementsByTagName("tr");
    
    for (let i = 0; i < tr.length; i++) {
        const td = tr[i].getElementsByTagName("td");
        let found = false;
        
        for (let j = 0; j < td.length; j++) {
            if (td[j]) {
                const txtValue = td[j].textContent || td[j].innerText;
                if (txtValue.toUpperCase().indexOf(filter) > -1) {
                    found = true;
                    break;
                }
            }
        }
        
        tr[i].style.display = found ? "" : "none";
    }
}

// Confirm before deletion
function confirmDelete(message = 'Are you sure you want to delete this item?') {
    return confirm(message);
}

// Copy to clipboard
function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(() => {
        alert('Copied to clipboard!');
    }).catch(err => {
        console.error('Failed to copy: ', err);
    });
}

// Toggle password visibility
function togglePassword(id) {
    const input = document.getElementById(id);
    const type = input.getAttribute('type') === 'password' ? 'text' : 'password';
    input.setAttribute('type', type);
}

// Export table to CSV
function exportToCSV(tableId, filename = 'export.csv') {
    const table = document.getElementById(tableId);
    const rows = table.querySelectorAll('tr');
    const csv = [];
    
    for (let i = 0; i < rows.length; i++) {
        const row = [], cols = rows[i].querySelectorAll('td, th');
        
        for (let j = 0; j < cols.length; j++) {
            // Clean innerText: remove commas, newlines
            const data = cols[j].innerText.replace(/(\r\n|\n|\r)/gm, '').replace(/(\s\s)/gm, ' ');
            row.push('"' + data + '"');
        }
        
        csv.push(row.join(','));
    }
    
    // Download CSV file
    const csvString = csv.join('\n');
    const blob = new Blob([csvString], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement("a");
    
    if (link.download !== undefined) {
        const url = URL.createObjectURL(blob);
        link.setAttribute("href", url);
        link.setAttribute("download", filename);
        link.style.visibility = 'hidden';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }
}

// Load more data (pagination)
let currentPage = 1;
function loadMore(tableId, url, perPage = 10) {
    currentPage++;
    fetch(`${url}?page=${currentPage}&per_page=${perPage}`)
        .then(response => response.json())
        .then(data => {
            if (data.length > 0) {
                const table = document.getElementById(tableId);
                const tbody = table.querySelector('tbody');
                
                data.forEach(item => {
                    const row = document.createElement('tr');
                    // Add row HTML based on your data structure
                    tbody.appendChild(row);
                });
            } else {
                document.getElementById('loadMoreBtn').style.display = 'none';
            }
        });
}

// Form validation
function validateForm(formId) {
    const form = document.getElementById(formId);
    const inputs = form.querySelectorAll('input[required], select[required], textarea[required]');
    let isValid = true;
    
    inputs.forEach(input => {
        if (!input.value.trim()) {
            isValid = false;
            input.classList.add('is-invalid');
        } else {
            input.classList.remove('is-invalid');
        }
    });
    
    return isValid;
}

// Auto-suggest for search
function setupAutoSuggest(inputId, suggestionsUrl) {
    const input = document.getElementById(inputId);
    const suggestionsBox = document.createElement('div');
    suggestionsBox.className = 'autosuggest-box';
    input.parentNode.appendChild(suggestionsBox);
    
    input.addEventListener('input', function() {
        const query = this.value;
        
        if (query.length < 2) {
            suggestionsBox.style.display = 'none';
            return;
        }
        
        fetch(`${suggestionsUrl}?q=${encodeURIComponent(query)}`)
            .then(response => response.json())
            .then(data => {
                suggestionsBox.innerHTML = '';
                
                if (data.length > 0) {
                    data.forEach(item => {
                        const suggestion = document.createElement('div');
                        suggestion.className = 'suggestion-item';
                        suggestion.textContent = item;
                        suggestion.addEventListener('click', function() {
                            input.value = item;
                            suggestionsBox.style.display = 'none';
                        });
                        suggestionsBox.appendChild(suggestion);
                    });
                    suggestionsBox.style.display = 'block';
                } else {
                    suggestionsBox.style.display = 'none';
                }
            });
    });
    
    // Hide suggestions when clicking outside
    document.addEventListener('click', function(e) {
        if (!input.contains(e.target) && !suggestionsBox.contains(e.target)) {
            suggestionsBox.style.display = 'none';
        }
    });
}

// Stock alert check
function checkStockAlerts() {
    fetch('../api/check-stock.php')
        .then(response => response.json())
        .then(data => {
            if (data.low_stock_count > 0) {
                showNotification(`⚠️ ${data.low_stock_count} items are low in stock!`);
            }
        });
}

// Show notification
function showNotification(message, type = 'info') {
    const notification = document.createElement('div');
    notification.className = `alert alert-${type} alert-dismissible fade show`;
    notification.innerHTML = `
        ${message}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    `;
    
    document.body.appendChild(notification);
    
    // Auto remove after 5 seconds
    setTimeout(() => {
        notification.remove();
    }, 5000);
}

// Check for updates
function checkForUpdates() {
    const currentVersion = '1.0';
    fetch('../api/check-updates.php')
        .then(response => response.json())
        .then(data => {
            if (data.version > currentVersion) {
                showNotification(`New version ${data.version} available!`, 'warning');
            }
        });
}

// Initialize when page loads
document.addEventListener('DOMContentLoaded', function() {
    // Check stock alerts every 5 minutes
    setInterval(checkStockAlerts, 300000);
    
    // Check for updates daily
    if (localStorage.getItem('lastUpdateCheck') !== new Date().toDateString()) {
        checkForUpdates();
        localStorage.setItem('lastUpdateCheck', new Date().toDateString());
    }
    
    // Add enter key support for forms
    document.querySelectorAll('form').forEach(form => {
        form.addEventListener('keypress', function(e) {
            if (e.key === 'Enter' && e.target.tagName !== 'TEXTAREA') {
                e.preventDefault();
            }
        });
    });
});