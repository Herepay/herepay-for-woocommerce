jQuery(document).ready(function($) {
    // API data is untrusted: always insert it with .text(), never as HTML.
    function notice(type, message) {
        return $('<div>').addClass('notice notice-' + type).append($('<p>').text(message));
    }

    function detailRow(label, value) {
        if (value !== null && typeof value === 'object' && !value.jquery) {
            value = JSON.stringify(value);
        }
        var cell = $('<td>');
        if (value && value.jquery) {
            cell.append(value);
        } else {
            cell.text(String(value));
        }
        return $('<tr>').append($('<th>').text(label + ':'), cell);
    }

    // Test API Connection
    $('#test-connection').on('click', function() {
        var button = $(this);
        var resultDiv = $('#connection-result');
        
        button.prop('disabled', true).text('Testing...');
        resultDiv.html('<div class="spinner is-active"></div>');
        
        $.ajax({
            url: herepay_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'herepay_test_connection',
                nonce: herepay_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    var message = response.data.message;
                    if (response.data.note) {
                        message += ' (' + response.data.note + ')';
                    }
                    resultDiv.empty().append(notice('success', message + ' (' + response.data.channels_count + ' payment channels available)'));
                } else {
                    var errorNotice = notice('error', response.data.message);
                    if (response.data.debug) {
                        errorNotice.find('p').append('<br>', $('<small>').text('Debug: ' + response.data.debug));
                    }
                    resultDiv.empty().append(errorNotice);
                }
            },
            error: function(xhr, status, error) {
                var errorMsg = 'Connection test failed. Please try again.';
                if (xhr.responseText) {
                    try {
                        var response = JSON.parse(xhr.responseText);
                        if (response.data && response.data.message) {
                            errorMsg = response.data.message;
                        }
                    } catch (e) {
                        // Fallback to generic error
                    }
                }
                resultDiv.empty().append(notice('error', errorMsg));
            },
            complete: function() {
                button.prop('disabled', false).text('Test API Connection');
            }
        });
    });
    
    // Check Transaction Status
    $('#check-transaction').on('click', function() {
        checkTransactionStatus($('#transaction-code').val(), $('#transaction-result'));
    });
    
    // Check status buttons in table
    $('.check-status-btn').on('click', function() {
        var paymentCode = $(this).data('code');
        var resultDiv = $('<div class="transaction-status-result"></div>');
        $(this).closest('tr').after('<tr class="transaction-status-row"><td colspan="6"></td></tr>');
        $(this).closest('tr').next().find('td').append(resultDiv);
        
        checkTransactionStatus(paymentCode, resultDiv);
    });
    
    function checkTransactionStatus(paymentCode, resultDiv) {
        paymentCode = String(paymentCode);
        if (!paymentCode.trim()) {
            resultDiv.html('<div class="notice notice-warning"><p>Please enter a payment code.</p></div>');
            return;
        }
        
        resultDiv.html('<div class="spinner is-active"></div>');
        
        $.ajax({
            url: herepay_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'herepay_check_transaction',
                payment_code: paymentCode,
                nonce: herepay_ajax.nonce
            },
            success: function(response) {
                
                if (response.success) {
                    var data = response.data.data || response.data || {};
                    
                    var result = $('<div class="notice notice-info"></div>');
                    result.append($('<h4>').text('Transaction Status for: ' + paymentCode));
                    
                    // Check if we have any data to display
                    if (Object.keys(data).length === 0) {
                        result.append($('<p>').text('No transaction data found for this payment code.'));
                    } else {
                        var table = $('<table class="transaction-details-table"></table>');
                        
                        if (data.status) {
                            var statusValue = String(data.status); // Convert to string to be safe
                            var statusClass = statusValue.toLowerCase().replace(/[^a-z0-9]/g, '-');
                            table.append(detailRow('Status', $('<span>').addClass('status-badge status-' + statusClass).text(statusValue)));
                        }
                        
                        var labels = {
                            amount: 'Amount',
                            transaction_id: 'Transaction ID',
                            payment_method: 'Payment Method',
                            bank_prefix: 'Bank',
                            created_at: 'Created',
                            updated_at: 'Updated'
                        };
                        Object.keys(labels).forEach(function(key) {
                            if (data[key]) {
                                table.append(detailRow(labels[key], key === 'amount' ? 'RM ' + data[key] : data[key]));
                            }
                        });
                        
                        // Show any additional fields
                        Object.keys(data).forEach(function(key) {
                            if (key !== 'status' && !labels.hasOwnProperty(key)) {
                                table.append(detailRow(key.charAt(0).toUpperCase() + key.slice(1), data[key]));
                            }
                        });
                        
                        result.append(table);
                    }
                    
                    resultDiv.empty().append(result);
                } else {
                    var errorMessage = response.data && response.data.message ? response.data.message : 'Unknown error occurred';
                    resultDiv.empty().append(notice('error', errorMessage));
                }
            },
            error: function() {
                resultDiv.html('<div class="notice notice-error"><p>Failed to check transaction status. Please try again.</p></div>');
            }
        });
    }
    
    // Copy webhook URL
    $('.copy-webhook-url').on('click', function() {
        var url = $(this).data('url');
        navigator.clipboard.writeText(url).then(function() {
            alert('Webhook URL copied to clipboard!');
        });
    });
    
    // Auto-refresh transaction table
    if ($('.herepay-logs-card').length) {
        setInterval(function() {
            // Auto refresh every 30 seconds
            location.reload();
        }, 30000);
    }
});
