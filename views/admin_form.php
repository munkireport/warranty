<?php $this->view('partials/head')?>

<div class="container">
    <div class="row">
        <div class="col-lg-6">
            <h3>Update Warranty Status</h3>
            <p>Update warranty status of the clients</p>
            <div class="form-group">
                <button id="update-status" class="btn btn-default">Update</button>
            </div>

            <div class="alert alert-success hidden" role="alert" id="update-result"></div>
        </div>

        <div class="col-lg-6">
            <h3>Update Warranty Information</h3>
            <?php if($result):?>
                <div class="alert alert-success alert-dismissible" role="alert">Updated entries: <?=$result['updated']?></div>
                <div class="alert alert-info alert-dismissible" role="alert">CSV entries: <?=$result['csv_entries']?></div>
                <div class="alert alert-warning alert-dismissible" role="alert">Invalid entries: <?=$result['invalid']?></div>
            <?php endif?>

            <p class="help-block">CSV file format (header required): 
                <pre>
"serial_number","purchase_date","end_date"
"3X6RHPJ3P7QM","2016-06-09","2020-06-09"
"CLJW1VCQMD6N","2020-04-14","2024-04-14"
"8WSF8O4BHDNK","2019-10-18","2023-10-18"</pre>
            </p>

            <form action="" method="post" enctype="multipart/form-data">
                <input type="hidden" name="_token" value="<?php echo getCSRF();?>">
                <div class="form-group">
                    <label for="csv">Select csv file</label>
                    <input type="file" name="csv" id="csv" accept=".csv">
                </div>
                <button type="submit" class="btn btn-default">Upload</button>
            </form>

            <hr>
            <h3>Hardware Age Source Breakdown</h3>
            <p class="help-block">Shows which source is currently used to derive hardware age for clients in scope.</p>
            <div class="form-group">
                <button id="rebuild-age-fields" class="btn btn-default">Rebuild Warranty Fields (AppleCare Wins)</button>
            </div>
            <div class="alert alert-success hidden" role="alert" id="rebuild-age-result"></div>
            <div id="age-source-stats">Loading...</div>

            <hr>
            <h3>Warranty Data Sanity (No AppleCare)</h3>
            <p class="help-block">Flags devices without AppleCare where warranty expiry date is older than estimated manufacture date.</p>
            <div class="form-group">
                <button id="refresh-sanity-stats" class="btn btn-default">Refresh Sanity Report</button>
                <button id="fix-sanity-mismatches" class="btn btn-warning" style="margin-left:8px;">Fix Mismatches (Set Unknown)</button>
            </div>
            <div class="alert alert-success hidden" role="alert" id="sanity-fix-result"></div>
            <div id="sanity-stats">Loading...</div>
        </div>
    </div>
</div>

<script>
    $('#update-status').click(function (e) {
          $(this).attr('disabled', true);
          var $btn = $(this);

          function done () {
            $btn.attr('disabled', false);
            $('#update-result').removeClass('hidden');
          }

          $.post(appUrl + '/module/warranty/update_status', function (data) {
            done();
            $('#update-result').text('Updated: ' + data['updated'] + ' clients');
          }, 'json');
    });

    $('#rebuild-age-fields').click(function (e) {
        $(this).attr('disabled', true);
        var $btn = $(this);

        function done () {
            $btn.attr('disabled', false);
            $('#rebuild-age-result').removeClass('hidden');
        }

        $.post(appUrl + '/module/warranty/rebuild_age_fields', function (data) {
            done();
            if (data.success) {
                var ageNote = data.age_fields_present ? '' : ' (age_* columns not present)';
                $('#rebuild-age-result')
                    .removeClass('alert-danger')
                    .addClass('alert-success')
                    .text('Scanned: ' + data.scanned + ' clients, updated: ' + data.updated + ' warranty records' + ageNote);
                renderAgeSourceStats();
            } else {
                $('#rebuild-age-result')
                    .removeClass('alert-success')
                    .addClass('alert-danger')
                    .text(data.message || 'Unable to rebuild age fields.');
            }
        }, 'json').fail(function () {
            done();
            $('#rebuild-age-result')
                .removeClass('alert-success')
                .addClass('alert-danger')
                .text('Unable to rebuild age fields.');
        });
    });

    function renderAgeSourceStats() {
        $.getJSON(appUrl + '/module/warranty/age_source_stats', function (data) {
            if (!data.available) {
                $('#age-source-stats').html('<div class="alert alert-warning">' + data.message + '</div>');
                return;
            }

            var rows = data.rows || [];
            if (!rows.length) {
                $('#age-source-stats').html('<div class="alert alert-info">No age source data available yet.</div>');
                return;
            }

            var labels = {
                applecare_start_date: 'AppleCare earliest startDateTime',
                est_mfg_date: 'Warranty est_mfg_date',
                purchase_date: 'Warranty purchase_date',
                none: 'No usable source'
            };

            var html = '<table class="table table-striped"><thead><tr><th>Source</th><th>Count</th></tr></thead><tbody>';
            rows.forEach(function(row) {
                var key = row.age_source || 'none';
                var label = labels[key] || key;
                html += '<tr><td>' + label + '</td><td>' + row.count + '</td></tr>';
            });
            html += '<tr><td><strong>Unknown bucket</strong></td><td><strong>' + (data.unknown_count || 0) + '</strong></td></tr>';
            html += '</tbody></table>';

            $('#age-source-stats').html(html);
        }).fail(function () {
            $('#age-source-stats').html('<div class="alert alert-danger">Unable to load age source statistics.</div>');
        });
    }

    function renderSanityStats() {
        $.getJSON(appUrl + '/module/warranty/data_sanity_stats', function (data) {
            var html = '<div class="alert alert-info">Scanned: ' + (data.scanned || 0) + ' clients, mismatches: <strong>' + (data.mismatch_count || 0) + '</strong></div>';

            var ruleLabels = {
                end_before_est_mfg: 'End date before estimated manufacture date',
                purchase_before_est_mfg: 'Purchase date before estimated manufacture date',
                purchase_after_end: 'Purchase date after end date',
                status_supported_but_end_in_past: 'Supported status with end date in past',
                status_expired_but_end_in_future: 'Expired status with end date in future',
                invalid_est_mfg_date: 'Invalid estimated manufacture date',
                invalid_purchase_date: 'Invalid purchase date',
                invalid_end_date: 'Invalid end date'
            };

            var ruleCounts = data.rule_counts || {};
            var ruleKeys = Object.keys(ruleCounts);
            if (ruleKeys.length) {
                html += '<table class="table table-striped table-condensed"><thead><tr><th>Rule</th><th>Count</th></tr></thead><tbody>';
                ruleKeys.sort(function (a, b) { return ruleCounts[b] - ruleCounts[a]; });
                ruleKeys.forEach(function (rule) {
                    html += '<tr><td>' + (ruleLabels[rule] || rule) + '</td><td>' + ruleCounts[rule] + '</td></tr>';
                });
                html += '</tbody></table>';
            }

            var sample = data.sample || [];
            if (sample.length) {
                html += '<table class="table table-striped table-condensed"><thead><tr><th>Rule</th><th>Computer</th><th>Serial</th><th>Status</th><th>Est. Mfg</th><th>Est. Purchase</th><th>Expires</th><th>Gap (years)</th></tr></thead><tbody>';
                sample.forEach(function (row) {
                    var gapText = row.years_gap;
                    if (gapText === null || typeof gapText === 'undefined') {
                        gapText = '-';
                    }
                    html += '<tr>'
                        + '<td>' + (ruleLabels[row.rule] || row.rule || '') + '</td>'
                        + '<td>' + (row.computer_name || '') + '</td>'
                        + '<td>' + (row.serial_number || '') + '</td>'
                        + '<td>' + (row.status || '') + '</td>'
                        + '<td>' + (row.est_mfg_date || '') + '</td>'
                        + '<td>' + (row.purchase_date || '') + '</td>'
                        + '<td>' + (row.end_date || '') + '</td>'
                        + '<td>' + gapText + '</td>'
                        + '</tr>';
                });
                html += '</tbody></table>';
            }

            $('#sanity-stats').html(html);
        }).fail(function () {
            $('#sanity-stats').html('<div class="alert alert-danger">Unable to load sanity report.</div>');
        });
    }

    renderAgeSourceStats();
    renderSanityStats();

    $('#refresh-sanity-stats').click(function () {
        renderSanityStats();
    });

    $('#fix-sanity-mismatches').click(function () {
        var $btn = $(this);
        $btn.attr('disabled', true);

        function done() {
            $btn.attr('disabled', false);
            $('#sanity-fix-result').removeClass('hidden');
        }

        $.post(appUrl + '/module/warranty/fix_no_applecare_mismatches', function (data) {
            done();
            if (data.success) {
                $('#sanity-fix-result')
                    .removeClass('alert-danger')
                    .addClass('alert-success')
                    .text('Scanned: ' + data.scanned + ', matched: ' + data.matched + ', updated: ' + data.updated);
                renderSanityStats();
            } else {
                $('#sanity-fix-result')
                    .removeClass('alert-success')
                    .addClass('alert-danger')
                    .text(data.message || 'Unable to fix mismatches.');
            }
        }, 'json').fail(function () {
            done();
            $('#sanity-fix-result')
                .removeClass('alert-success')
                .addClass('alert-danger')
                .text('Unable to fix mismatches.');
        });
    });
</script>

<?php $this->view('partials/foot'); ?>