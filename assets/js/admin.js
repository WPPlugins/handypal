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
            if ($('#handypal-customization-form').length) { this.loadWidgetSettings(); window.setInterval(function() { HandyPalAdmin.refreshWhenClean(); }, 15000); }
        },

        /**
         * Bind event handlers
         */
        bindEvents: function() {
            $('#handypal-add-rule').on('click', function() {
                var pattern = $('#handypal-new-rule').val().trim();
                if (!pattern || pattern.charAt(0) !== '/') { HandyPalAdmin.widgetError('Enter a page path beginning with /.'); return; }
                HandyPalAdmin.sharedRules.rules.push({id:'wp_' + Date.now() + '_' + Math.random().toString(36).slice(2),pattern:pattern,enabled:true,createdAt:new Date().toISOString()});
                $('#handypal-new-rule').val(''); HandyPalAdmin.renderSharedRules();
            });
            $('#handypal-import-visibility').on('click', function() { HandyPalAdmin.adoptVisibility(true); });
            $('#handypal-adopt-visibility').on('click', function() { HandyPalAdmin.adoptVisibility(false); });
            $(window).on('focus', function() { HandyPalAdmin.refreshWhenClean(); });
            $(document).on('visibilitychange', function() { if (!document.hidden) { HandyPalAdmin.refreshWhenClean(); } });
            $('#handypal-reload-settings').on('click', function() { HandyPalAdmin.loadWidgetSettings(); });
            $('#handypal-customization-form').on('submit', this.saveWidgetSettings);
            $('#handypal-customization-fields').on('input change', 'input, select', function() { HandyPalAdmin.updateLauncherPreview(); });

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

        sharedRules: {mode:'show_all_except',rules:[]},
        widgetBaseline: null,
        widgetBusy: false,

        settingsRequest: function(changes) {
            var data = { action: 'handypal_widget_settings', nonce: handypalAdmin.settingsNonce };
            if (changes) { data.changes = JSON.stringify(changes); }
            return $.ajax({ url: handypalAdmin.ajaxUrl, type: 'POST', data: data });
        },

        loadWidgetSettings: function() {
            if (this.widgetBusy) { return; }
            this.widgetBusy = true;
            $('#handypal-customization-fields').prop('disabled', true);
            $('#handypal-reload-settings').prop('disabled', true);
            $('#handypal-customization-status').text('Loading your current settings…').removeClass('handypal-settings-error');
            this.settingsRequest().done(function(response) {
                if (response.success) {
                    HandyPalAdmin.applyWidgetSettings(response.data);
                    $('#handypal-customization-status').text('Settings loaded from HandyPal.');
                    $('#handypal-customization-fields').prop('disabled', false);
                } else { HandyPalAdmin.widgetError(response.data && response.data.message); }
            }).fail(function(xhr) { HandyPalAdmin.widgetError(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message); })
              .always(function() { HandyPalAdmin.widgetBusy = false; $('#handypal-reload-settings').prop('disabled', false); });
        },

        applyWidgetSettings: function(data) {
            this.widgetBaseline = data;
            var appearance = data.customization;
            $('#handypal-primary-color').val(appearance.primaryColor);
            ['position', 'icon', 'size'].forEach(function(key) { $('#handypal-' + key).val(appearance[key]); });
            $('#handypal-show-widget').prop('checked', appearance.showWidget !== false);
            this.sharedRules = JSON.parse(JSON.stringify(appearance.pageRules || {mode:'show_all_except',rules:[]}));
            $('#handypal-rule-mode').val(this.sharedRules.mode);
            this.renderSharedRules();
            $('#handypal-legacy-visibility').prop('hidden', !data.legacyVisibility);
            $('#handypal-import-visibility').prop('disabled', !!(data.legacyVisibility && data.legacyVisibility.unsupported));
            $('#handypal-import-warning').text(data.legacyVisibility && data.legacyVisibility.unsupported ? 'Some old selections use query-string URLs. Enter shared path rules or use HandyPal visibility instead.' : '');
            var $groups = $('#handypal-remediation-groups').empty();
            data.categories.forEach(function(category) {
                var $group = $('<details>').addClass('handypal-fix-group');
                $('<summary>').text(category.name).appendTo($group);
                category.features.forEach(function(feature) {
                    var id = 'handypal-fix-' + feature.key;
                    var $row = $('<div>').addClass('handypal-fix-row');
                    $('<input>', {type:'checkbox', id:id, 'data-fix-key':feature.key}).prop('checked', data.remediation[feature.key] === true).appendTo($row);
                    var $label = $('<label>', {for:id}).appendTo($row);
                    $('<strong>').text(feature.title).appendTo($label);
                    $('<span>').addClass('description').text(feature.description).appendTo($label);
                    $row.appendTo($group);
                });
                $group.appendTo($groups);
            });
            this.updateLauncherPreview();
        },

        saveWidgetSettings: function(event) {
            event.preventDefault();
            if (HandyPalAdmin.widgetBusy || !HandyPalAdmin.widgetBaseline) { return; }
            var current = HandyPalAdmin.currentWidgetSettings();
            var changes = {customization:{},remediation:{}};
            Object.keys(current).forEach(function(key) {
                if (JSON.stringify(current[key]) !== JSON.stringify(HandyPalAdmin.widgetBaseline.customization[key])) { changes.customization[key] = current[key]; }
            });
            $('[data-fix-key]').each(function() {
                var key = $(this).attr('data-fix-key');
                if (this.checked !== HandyPalAdmin.widgetBaseline.remediation[key]) { changes.remediation[key] = this.checked; }
            });
            if (!Object.keys(changes.customization).length && !Object.keys(changes.remediation).length) {
                $('#handypal-customization-status').text('No changes to save.'); return;
            }
            HandyPalAdmin.widgetBusy = true;
            $('#handypal-customization-fields, #handypal-reload-settings').prop('disabled', true);
            $('#handypal-customization-status').text('Saving to HandyPal…').removeClass('handypal-settings-error');
            HandyPalAdmin.settingsRequest(changes).done(function(response) {
                if (response.success) {
                    HandyPalAdmin.applyWidgetSettings(response.data);
                    $('#handypal-customization-status').text('Saved. Your website will use these settings on its next page load.');
                } else { HandyPalAdmin.widgetError(response.data && response.data.message); }
            }).fail(function(xhr) { HandyPalAdmin.widgetError(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message); })
              .always(function() { HandyPalAdmin.widgetBusy = false; $('#handypal-customization-fields, #handypal-reload-settings').prop('disabled', false); });
        },

        currentWidgetSettings: function() {
            this.sharedRules.mode = $('#handypal-rule-mode').val() || 'show_all_except';
            return {primaryColor:$('#handypal-primary-color').val(),position:$('#handypal-position').val(),icon:$('#handypal-icon').val(),size:$('#handypal-size').val(),showWidget:$('#handypal-show-widget').is(':checked'),pageRules:this.sharedRules};
        },

        refreshWhenClean: function() {
            if (!this.widgetBaseline || this.widgetBusy || document.hidden || $('#handypal-customization-fields').find('input:focus, select:focus, textarea:focus').length || $('#handypal-new-rule').val()) { return; }
            var current = this.currentWidgetSettings();
            var dirty = Object.keys(current).some(function(key) { return JSON.stringify(current[key]) !== JSON.stringify(HandyPalAdmin.widgetBaseline.customization[key]); });
            $('[data-fix-key]').each(function() { if (this.checked !== HandyPalAdmin.widgetBaseline.remediation[$(this).attr('data-fix-key')]) { dirty = true; } });
            if (!dirty) { this.loadWidgetSettings(); }
        },

        renderSharedRules: function() {
            var $list = $('#handypal-shared-rules').empty();
            this.sharedRules.rules.forEach(function(rule) {
                var $row = $('<li>').addClass('handypal-fix-row');
                var $label = $('<label>').appendTo($row);
                $('<input>', {type:'checkbox'}).prop('checked',rule.enabled).on('change',function() { rule.enabled = this.checked; }).appendTo($label);
                $('<span>').text(' ' + rule.pattern).appendTo($label);
                $('<button>', {type:'button','aria-label':'Remove ' + rule.pattern}).addClass('button').text('Remove').on('click',function() {
                    HandyPalAdmin.sharedRules.rules = HandyPalAdmin.sharedRules.rules.filter(function(candidate) { return candidate.id !== rule.id; });
                    HandyPalAdmin.renderSharedRules();
                }).appendTo($row);
                $row.appendTo($list);
            });
        },

        adoptVisibility: function(importLocal) {
            if (this.widgetBusy || !this.widgetBaseline) { return; }
            this.widgetBusy = true;
            var changes = importLocal ? {customization:{showWidget:this.widgetBaseline.legacyVisibility.showWidget,pageRules:this.widgetBaseline.legacyVisibility.pageRules},adoptVisibility:true} : {adoptVisibility:true};
            this.settingsRequest(changes).done(function(response) {
                if (response.success) { HandyPalAdmin.applyWidgetSettings(response.data); $('#handypal-customization-status').text('Visibility is now shared with HandyPal.'); }
                else { HandyPalAdmin.widgetError(response.data && response.data.message); }
            }).fail(function(xhr) { HandyPalAdmin.widgetError(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message); })
              .always(function() { HandyPalAdmin.widgetBusy = false; });
        },

        widgetError: function(message) {
            $('#handypal-customization-status').text(message || 'Unable to reach HandyPal. Please try again.').addClass('handypal-settings-error');
        },

        updateLauncherPreview: function() {
            var position = $('#handypal-position').val() || 'bottom-right';
            var icon = $('#handypal-icon').val();
            var icons = {accessibility:'dashicons-universal-access-alt',eye:'dashicons-visibility',wheelchair:'dashicons-universal-access',settings:'dashicons-admin-generic'};
            $('#handypal-preview-button').css('background-color', $('#handypal-primary-color').val())
                .attr('class', 'preview-' + position + ($('#handypal-size').val() === 'mini' ? ' preview-mini' : ''))
                .find('span').attr('class', 'dashicons ' + (icons[icon] || icons.accessibility));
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
