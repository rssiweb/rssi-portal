<script>
    $(function() {
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        } [c]));
        // ---------- person search (same endpoint as before) ----------
        function personSelect(sel, opts) {
            const $s = $(sel);
            if (!$s.length) return $s;
            return $s.select2(Object.assign({
                width: '100%',
                minimumInputLength: 2,
                allowClear: !$s.prop('multiple'),
                placeholder: 'Search ' + HUB.person.toLowerCase() + ' by name, ID or mobile',
                ajax: {
                    url: 'search_beneficiaries.php',
                    dataType: 'json',
                    delay: 250,
                    data: p => Object.assign({
                        q: p.term,
                        sources: HUB.source
                    }, opts.female ? {
                        gender: 'Female'
                    } : {}),
                    processResults: d => ({
                        results: d.results || []
                    })
                }
            }, opts.modal ? {
                dropdownParent: $(opts.modal)
            } : {}));
        }
        personSelect('#studentSelect', {
            modal: '#addHealthRecordModal'
        });
        personSelect('#periodStudentSelect', {
            modal: '#addPeriodRecordModal',
            female: true
        });
        personSelect('#padStudentSelect', {
            modal: '#addPadDistributionModal',
            female: true
        });
        personSelect('#studentGrowth', {});

        // ---------- health check form ----------
        $('#height, #weight').on('input', function() {
            const hgt = parseFloat($('#height').val()) / 100,
                w = parseFloat($('#weight').val());
            $('#bmi').val(hgt > 0 && w > 0 ? (w / (hgt * hgt)).toFixed(1) : '');
        });
        $('input[name="abha_status"]').on('change', function() {
            const no = this.value === 'no';
            $('#appointmentSection').toggle(no).find('input').prop('required', no);
        });
        $('#cycleStart').on('change', function() {
            $('#cycleEnd').attr('min', this.value);
        });

        // ---------- pads ----------
        const padModal = document.getElementById('addPadDistributionModal') ? new bootstrap.Modal('#addPadDistributionModal') : null;
        $('#openPad').on('click', () => {
            $('#padStudentSelect').val(null).trigger('change');
            padModal.show();
        });
        $(document).on('click', '.distribute-again', function() {
            const $s = $('#padStudentSelect');
            $s.val(null).trigger('change');
            $s.append(new Option(this.dataset.name, this.dataset.id, true, true)).trigger('change');
            if ($('#bulkDistribution').is(':checked')) $('#bulkDistribution').prop('checked', false).trigger('change');
            padModal.show();
        });
        $('#bulkDistribution').on('change', function() {
            const on = this.checked;
            $('#bulkDistributionOptions').toggle(on);
            $('#padPickWrap').toggle(!on);
            $('#padStudentSelect').prop({
                disabled: on,
                required: !on
            });
            $('#bulkClassSelect').prop('required', on);
        });

        // one click only: show "Saving…" on submit
        $('#healthRecordForm, #periodRecordForm, #padDistributionForm').on('submit', function() {
            $(this).find('button[type=submit]').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
        });

        // ---------- view / print ----------
        const viewModal = new bootstrap.Modal('#viewRecordModal');
        const names = {
            health: 'Health check',
            period: 'Period record',
            pad: 'Pad distribution'
        };
        let viewing = null;
        $(document).on('click', '.view-record', function() {
            viewing = {
                type: this.dataset.type,
                id: this.dataset.id
            };
            $('#viewModalTitle').text(names[viewing.type] || 'Record');
            $('#viewRecordContent').html('<div class="text-center py-5"><div class="spinner-border text-primary"></div></div>');
            viewModal.show();
            fetch(`get_record.php?type=${encodeURIComponent(viewing.type)}&id=${encodeURIComponent(viewing.id)}&mode=view`)
                .then(r => r.ok ? r.text() : r.text().then(t => Promise.reject(new Error(t || r.statusText))))
                .then(html => $('#viewRecordContent').html(html))
                .catch(e => $('#viewRecordContent').html(`<div class="alert alert-danger mb-0">Could not load the record: ${esc(e.message)}</div>`));
        });
        $('#printRecordBtn').on('click', () => {
            if (viewing) window.open(`print_record.php?type=${encodeURIComponent(viewing.type)}&id=${encodeURIComponent(viewing.id)}`, '_blank');
        });

        // ---------- edit ----------
        const editModal = new bootstrap.Modal('#editRecordModal');
        $(document).on('click', '.edit-record', function() {
            const type = this.dataset.type,
                id = this.dataset.id;
            $('#editModalTitle').text('Edit ' + (names[type] || 'record').toLowerCase());
            $('#editRecordContent').html('<div class="text-center py-5"><div class="spinner-border text-primary"></div></div>');
            $('#editRecordForm').attr('action', `save_record.php?type=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}`);
            editModal.show();
            fetch(`get_record.php?type=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}&mode=edit`)
                .then(r => r.ok ? r.text() : r.text().then(t => Promise.reject(new Error(t || r.statusText))))
                .then(html => $('#editRecordContent').html(html))
                .catch(e => $('#editRecordContent').html(`<div class="alert alert-danger mb-0">Could not load the record: ${esc(e.message)}</div>`));
        });
        $('#editRecordForm').on('submit', function(e) {
            e.preventDefault();
            const $b = $(this).find('button[type=submit]'),
                old = $b.html();
            $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
            fetch(this.action, {
                    method: 'POST',
                    body: new FormData(this)
                })
                .then(r => r.json().then(d => r.ok ? d : Promise.reject(new Error(d.error || 'Could not save'))))
                .then(() => location.reload())
                .catch(err => {
                    alert(err.message);
                    $b.prop('disabled', false).html(old);
                });
        });

        // ---------- symptoms ----------
        const symModal = new bootstrap.Modal('#addSymptomsModal');
        $(document).on('click', '.add-symptoms', function() {
            $('#periodRecordId').val(this.dataset.id);
            $('#symptomsForm textarea').val('');
            symModal.show();
        });
        $('#symptomsForm').on('submit', function(e) {
            e.preventDefault();
            const $b = $(this).find('button[type=submit]'),
                old = $b.html();
            $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
            fetch(this.action, {
                    method: 'POST',
                    body: new FormData(this)
                })
                .then(r => r.json())
                .then(d => {
                    if (!d.success) throw new Error(d.message || d.error || 'Could not save');
                    location.reload();
                })
                .catch(err => {
                    alert(err.message);
                    $b.prop('disabled', false).html(old);
                });
        });

        // ---------- photo ----------
        $(document).on('click', '.hh-photo', function() {
            $('#photoModalImg').attr('src', this.dataset.src);
            new bootstrap.Modal('#photoModal').show();
        });

        // ---------- dashboard growth chart (students) ----------
        const g = document.getElementById('growthChart');
        if (g && window.Chart) {
            fetch('get_chart_data.php?academic_year=' + encodeURIComponent(HUB.ay))
                .then(r => r.json())
                .then(d => {
                    if (!d || !d.months || !d.months.length) {
                        g.parentNode.style.display = 'none';
                        $('#growthEmpty').removeClass('d-none');
                        return;
                    }
                    new Chart(g, {
                        type: 'line',
                        data: {
                            labels: d.months,
                            datasets: [{
                                label: 'Average height (cm)',
                                data: d.avg_height,
                                borderColor: '#1a73e8',
                                backgroundColor: 'rgba(26,115,232,.08)',
                                tension: .3,
                                yAxisID: 'y'
                            }, {
                                label: 'Average weight (kg)',
                                data: d.avg_weight,
                                borderColor: '#e37400',
                                backgroundColor: 'rgba(227,116,0,.08)',
                                tension: .3,
                                yAxisID: 'y1'
                            }]
                        },
                        options: {
                            maintainAspectRatio: false,
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            plugins: {
                                legend: {
                                    position: 'bottom'
                                }
                            },
                            scales: {
                                y: {
                                    position: 'left',
                                    title: {
                                        display: true,
                                        text: 'cm'
                                    },
                                    grid: {
                                        color: '#f1f3f4'
                                    }
                                },
                                y1: {
                                    position: 'right',
                                    title: {
                                        display: true,
                                        text: 'kg'
                                    },
                                    grid: {
                                        display: false
                                    }
                                },
                                x: {
                                    grid: {
                                        display: false
                                    }
                                }
                            }
                        }
                    });
                })
                .catch(() => {});
        }
    });
</script>
