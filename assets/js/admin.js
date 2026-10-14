/**
 * HandyPal Admin JavaScript
 */
(function($) {
    'use strict';

    var HandyPalAdmin = {
        /**
         * Initialize
         */
        init: function() {
            this.bindEvents();
        },

        /**
         * Bind event handlers
         */
        bindEvents: function() {
            // Toggle token visibility
            $('#handypal-toggle-token').on('click', this.toggleTokenVisibility);

            // Verify connection button
            $('#handypal-verify-connection').on('click', this.verifyConnection);

            // Page filter handlers
            $('#handypal-add-page').on('click', this.addExcludedPage);
            $(document).on('click', '.handypal-remove-page', this.removeExcludedPage);

            // Page filter mode toggle
            $('input[name="handypal_settings[page_filter_mode]"]').on('change', this.updateFilterHint);

            // Auto-update toggle
            $('#handypal-auto-update-toggle').on('change', this.toggleAutoUpdate);
        },

        /**
         * Toggle token field visibility
         */
        toggleTokenVisibility: function() {
            var $input = $('#handypal_token');
            var $icon = $(this).find('.dashicons');

            if ($input.attr('type') === 'password') {
                $input.attr('type', 'text');
                $icon.removeClass('dashicons-visibility').addClass('dashicons-hidden');
            } else {
                $input.attr('type', 'password');
                $icon.removeClass('dashicons-hidden').addClass('dashicons-visibility');
            }
        },

        /**
         * Verify connection via AJAX
         */
        verifyConnection: function() {
            var $button = $(this);
            var $statusBox = $('#handypal-connection-status');
            var $icon = $button.find('.dashicons');

            // Prevent double-click
            if ($button.hasClass('disabled')) {
                return;
            }

            // Set loading state
            $button.addClass('disabled');
            $icon.addClass('handypal-spinner');

            $.ajax({
                url: handypalAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'handypal_validate_token',
                    nonce: handypalAdmin.nonce
                },
                success: function(response) {
                    if (response.success) {
                        HandyPalAdmin.showSuccess(response.data);
                    } else {
                        HandyPalAdmin.showError(response.data);
                    }
                },
                error: function() {
                    HandyPalAdmin.showError({
                        message: 'Connection failed. Please try again.'
                    });
                },
                complete: function() {
                    $button.removeClass('disabled');
                    $icon.removeClass('handypal-spinner');
                }
            });
        },

        /**
         * Show success message
         */
        showSuccess: function(data) {
            var $statusBox = $('#handypal-connection-status');

            $statusBox
                .removeClass('status-warning status-error status-info')
                .addClass('status-success');

            var html = '<div class="handypal-status-icon">' +
                '<span class="dashicons dashicons-yes-alt"></span>' +
                '</div>' +
                '<div class="handypal-status-content">' +
                '<h3>' + handypalAdmin.strings.connected + '</h3>';

            if (data.website && data.website.name) {
                html += '<p><strong>Website:</strong> ' + this.escapeHtml(data.website.name) + '</p>';
            }

            if (data.subscription && data.subscription.status) {
                var status = data.subscription.status.toLowerCase();
                html += '<p><strong>Status:</strong> ' +
                    '<span class="handypal-badge badge-' + status + '">' +
                    this.capitalize(status) + '</span></p>';
            }

            if (data.lastScan && data.lastScan.score !== null) {
                html += '<p><strong>Score:</strong> ' + this.escapeHtml(String(data.lastScan.score)) + '/100</p>';
            }

            html += '<p class="handypal-last-check">Just now</p>' +
                '</div>' +
                '<div class="handypal-status-action">' +
                '<button type="button" id="handypal-verify-connection" class="button">' +
                '<span class="dashicons dashicons-update"></span> Verify</button>' +
                '</div>';

            $statusBox.html(html);

            // Re-bind verify button
            $('#handypal-verify-connection').on('click', this.verifyConnection);
        },

        /**
         * Show error message
         */
        showError: function(data) {
            var $statusBox = $('#handypal-connection-status');

            $statusBox
                .removeClass('status-success status-info')
                .addClass('status-error');

            var html = '<div class="handypal-status-icon">' +
                '<span class="dashicons dashicons-warning"></span>' +
                '</div>' +
                '<div class="handypal-status-content">' +
                '<h3>' + handypalAdmin.strings.error + '</h3>' +
                '<p>' + this.escapeHtml(data.message || 'Verification failed.') + '</p>' +
                '</div>' +
                '<div class="handypal-status-action">' +
                '<button type="button" id="handypal-verify-connection" class="button">' +
                '<span class="dashicons dashicons-update"></span> Retry</button>' +
                '</div>';

            $statusBox.html(html);

            // Re-bind verify button
            $('#handypal-verify-connection').on('click', this.verifyConnection);
        },

        /**
         * Add a page to the exclusion list
         */
        addExcludedPage: function() {
            var $select = $('#handypal-page-select');
            var $list = $('#handypal-excluded-list');
            var $hidden = $('#handypal_excluded_pages');

            var pageId = $select.val();
            var pageTitle = $select.find('option:selected').text();

            if (!pageId) {
                return;
            }

            // Add to list
            var html = '<li data-id="' + pageId + '">' +
                '<span class="page-title">' + HandyPalAdmin.escapeHtml(pageTitle) + '</span>' +
                '<button type="button" class="handypal-remove-page" title="Remove">' +
                '<span class="dashicons dashicons-no-alt"></span>' +
                '</button>' +
                '</li>';

            $list.append(html);

            // Remove from dropdown
            $select.find('option:selected').remove();
            $select.val('');

            // Update hidden field
            HandyPalAdmin.updateExcludedPages();
        },

        /**
         * Remove a page from the exclusion list
         */
        removeExcludedPage: function() {
            var $item = $(this).closest('li');
            var pageId = $item.data('id');
            var pageTitle = $item.find('.page-title').text();
            var $select = $('#handypal-page-select');

            // Add back to dropdown
            $select.append('<option value="' + pageId + '">' + HandyPalAdmin.escapeHtml(pageTitle) + '</option>');

            // Remove from list
            $item.remove();

            // Update hidden field
            HandyPalAdmin.updateExcludedPages();
        },

        /**
         * Update the hidden excluded pages field
         */
        updateExcludedPages: function() {
            var ids = [];
            $('#handypal-excluded-list li').each(function() {
                ids.push($(this).data('id'));
            });
            $('#handypal_excluded_pages').val(ids.join(','));
        },

        /**
         * Update the filter hint text when mode changes
         */
        updateFilterHint: function() {
            var mode = $('input[name="handypal_settings[page_filter_mode]"]:checked').val();
            var $hint = $('#handypal-filter-hint');

            if (mode === 'include') {
                $hint.text('The widget will only appear on the pages listed above.');
            } else {
                $hint.text('The widget will appear on all pages except those listed above.');
            }
        },

        /**
         * Escape HTML
         */
        escapeHtml: function(text) {
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        },

        /**
         * Capitalize first letter
         */
        capitalize: function(str) {
            return str.charAt(0).toUpperCase() + str.slice(1);
        },

        /**
         * Toggle auto-update setting
         */
        toggleAutoUpdate: function() {
            var $toggle = $(this);
            var isEnabled = $toggle.is(':checked');

            // Disable toggle while saving
            $toggle.prop('disabled', true);

            $.ajax({
                url: handypalAdmin.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'handypal_toggle_auto_update',
                    nonce: handypalAdmin.autoUpdateNonce,
                    auto_update: isEnabled ? '1' : '0'
                },
                success: function(response) {
                    if (!response.success) {
                        // Revert toggle on error
                        $toggle.prop('checked', !isEnabled);
                        alert(response.data.message || 'Failed to update setting.');
                    }
                },
                error: function() {
                    // Revert toggle on error
                    $toggle.prop('checked', !isEnabled);
                    alert('Connection failed. Please try again.');
                },
                complete: function() {
                    $toggle.prop('disabled', false);
                }
            });
        }
    };

    // Initialize on DOM ready
    $(document).ready(function() {
        HandyPalAdmin.init();
    });

})(jQuery);
