<?php

/**
 * Feedforward – reusable widget
 * ------------------------------------------------------------------
 * USAGE on any page (after <body>):
 *
 *   <?php include 'feedforward_widget.php'; ?>
 *   <?php echo feedforwardButton($array['goalsheetid']); ?>
 *
 * Any element with data-feedforward-goalsheet="ID" opens the screen.
 * If you write your own trigger, use an <a> (or keep a <button> OUTSIDE any
 * <fieldset disabled>), otherwise the browser disables it:
 *   <a href="#" class="btn btn-sm btn-info" data-feedforward-goalsheet="<?= $id ?>">Feedforward</a>
 *
 * Requires Bootstrap 5 JS + bootstrap-icons (already on your pages).
 * Safe to include more than once.
 */
if (!function_exists('feedforwardButton')) {
    function feedforwardButton($goalsheetid, $label = 'Feedforward', $class = 'btn btn-sm btn-outline-primary')
    {
        // Rendered as <a>, not <button>: a <button> inside a <fieldset disabled> (used on the
        // appraisal pages once a stage is submitted) is disabled by the browser. Links never are.
        return '<a href="#" role="button" class="' . htmlspecialchars($class) . '" data-feedforward-goalsheet="'
            . htmlspecialchars($goalsheetid) . '"><i class="bi bi-graph-up-arrow"></i> ' . htmlspecialchars($label) . '</a>';
    }
}
if (defined('FEEDFORWARD_WIDGET_LOADED')) return;
define('FEEDFORWARD_WIDGET_LOADED', true);
$FF_API_URL = $FF_API_URL ?? 'feedforward_api.php';
?>
<style>
    /* Never disable the Feedforward trigger: Bootstrap sets pointer-events:none + opacity
       on every .btn inside <fieldset disabled> and on .disabled/[disabled] buttons. */
    [data-feedforward-goalsheet],
    fieldset:disabled [data-feedforward-goalsheet],
    [data-feedforward-goalsheet].disabled,
    [data-feedforward-goalsheet]:disabled {
        pointer-events: auto !important;
        opacity: 1 !important;
        cursor: pointer;
    }

    #ffModal .modal-content {
        background: #f6f6f6;
    }

    #ffModal .ff-x {
        display: inline-block;
    }

    #ffModal .ff-close {
        display: inline-block;
        text-decoration: none;
        text-align: center;
    }

    #ffModal .ff-close:hover {
        color: #fff;
        filter: brightness(.95);
    }

    /* nothing inside the Feedforward screen may be disabled by a surrounding fieldset */
    #ffModal a,
    #ffModal .btn,
    #ffModal .btn-close {
        pointer-events: auto !important;
        opacity: 1;
        cursor: pointer;
    }

    #ffModal .btn-close {
        opacity: .5;
    }

    #ffModal .btn-close:hover {
        opacity: .75;
    }

    .ff-intro {
        font-size: .9rem;
        color: #444;
    }

    .ff-legend {
        display: flex;
        flex-wrap: wrap;
        gap: 1.5rem 3rem;
        align-items: center;
        margin: 1rem 0 1.5rem;
    }

    .ff-legend span {
        display: inline-flex;
        align-items: center;
        gap: .5rem;
        font-size: 1rem;
    }

    .ff-legend i {
        width: 8px;
        height: 22px;
        display: inline-block;
    }

    .ff-c-success {
        background: #4cb56f;
    }

    .ff-c-warning {
        background: #f39c12;
    }

    .ff-c-danger {
        background: #f0524f;
    }

    .ff-c-info {
        background: #2589c4;
    }

    .ff-c-secondary {
        background: #9aa0a6;
    }

    .ff-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 1.5rem;
    }

    @media (max-width: 1199px) {
        .ff-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 575px) {
        .ff-grid {
            grid-template-columns: 1fr;
        }
    }

    .ff-col {
        background: #fff;
        border-radius: 6px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, .08);
        padding: 1.25rem 1rem 2rem;
    }

    .ff-col-head {
        position: relative;
        text-align: center;
        font-weight: 700;
        font-size: 1.15rem;
        margin-bottom: 1.5rem;
    }

    .ff-info {
        position: absolute;
        right: 0;
        top: 0;
        border: 1px solid #777;
        border-radius: 3px;
        width: 22px;
        height: 22px;
        font-size: .75rem;
        line-height: 20px;
        text-align: center;
        color: #555;
        cursor: help;
        font-weight: 400;
    }

    .ff-tile {
        border: 1px solid #e3e3e3;
        border-radius: 3px;
        padding: .9rem;
        margin-bottom: 1.2rem;
        cursor: pointer;
    }

    .ff-tile:hover {
        border-color: #c9c9c9;
    }

    .ff-tile-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: .75rem;
    }

    .ff-label {
        font-size: 1.02rem;
        color: #222;
    }

    .ff-badge {
        min-width: 54px;
        height: 40px;
        padding: 0 6px;
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 2px;
        font-size: 1.05rem;
        flex-shrink: 0;
    }

    .ff-badge .bi {
        font-size: 1.6rem;
    }

    .ff-more {
        display: none;
        margin-top: .9rem;
        font-size: .9rem;
        color: #333;
    }

    .ff-tile.open .ff-more {
        display: block;
    }

    .ff-more a {
        display: inline-block;
        font-size: 1.05rem;
        margin-bottom: .6rem;
        text-decoration: none;
    }

    .ff-loading {
        text-align: center;
        padding: 4rem 0;
    }

    /* in-modal details panel (avoids stacked bootstrap modals) */
    .ff-overlay {
        position: fixed;
        inset: 0;
        background: rgba(33, 37, 41, .75);
        display: none;
        z-index: 1070;
        align-items: center;
        justify-content: center;
        padding: 1.5rem;
    }

    .ff-overlay.show {
        display: flex;
    }

    .ff-panel {
        background: #fff;
        opacity: 1;
        border-radius: 6px;
        width: 100%;
        max-width: 1000px;
        max-height: 88vh;
        padding: 2rem;
        display: flex;
        flex-direction: column;
        box-shadow: 0 10px 40px rgba(0, 0, 0, .35);
    }

    .ff-panel .table-responsive {
        overflow-y: auto;
        flex: 1 1 auto;
        min-height: 200px;
    }

    .ff-panel thead {
        position: sticky;
        top: 0;
        z-index: 1;
    }

    .ff-panel thead th {
        vertical-align: middle;
        border-color: #fff;
    }

    .ff-panel thead th.ff-group {
        text-align: center;
    }

    .ff-panel .ff-close {
        margin-top: 1.25rem;
    }

    .ff-panel h3 {
        text-align: center;
        font-weight: 400;
    }

    .ff-panel h6 {
        text-align: center;
        font-weight: 700;
        margin: .75rem 0 1.5rem;
    }

    .ff-panel table thead th {
        background: #2f86e6;
        color: #fff;
        font-weight: 600;
        white-space: nowrap;
    }

    .ff-panel .ff-close {
        align-self: flex-end;
        background: #f55a59;
        color: #fff;
        border: 0;
        padding: .6rem 2.2rem;
        border-radius: 4px;
        font-weight: 600;
    }
</style>

<div class="modal fade" id="ffModal" tabindex="-1" aria-labelledby="ffModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-lg-down modal-xl modal-dialog-scrollable" style="max-width:1500px">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ffModalTitle">Feedforward</h5>
                <a href="#" role="button" class="btn-close ff-x" data-bs-dismiss="modal" aria-label="Close"></a>
            </div>
            <div class="modal-body" id="ffBody"></div>
        </div>
    </div>
    <!-- Details popup: inside the modal element (keeps Bootstrap focus handling happy),
         outside modal-content (so the scrollable modal can't clip it) -->
    <div class="ff-overlay" id="ffOverlay">
        <div class="ff-panel" role="dialog" aria-modal="true">
            <h3 id="ffDetTitle"></h3>
            <h6 id="ffDetSub"></h6>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead id="ffDetHead"></thead>
                    <tbody id="ffDetBody"></tbody>
                </table>
            </div>
            <a href="#" role="button" class="ff-close" id="ffDetClose">CLOSE</a>
        </div>
    </div>
</div>

<script>
    (function() {
        const API = <?php echo json_encode($FF_API_URL); ?>;
        // If this widget was included inside a <form> or <fieldset disabled>, move the
        // screen to <body> so its controls are never disabled or submit the page's form.
        const ffModalEl = document.getElementById('ffModal');
        if (ffModalEl && ffModalEl.parentElement !== document.body) document.body.appendChild(ffModalEl);
        let modal, current = null;

        const el = (tag, attrs = {}, children = []) => {
            const n = document.createElement(tag);
            for (const [k, v] of Object.entries(attrs)) {
                if (k === 'text') n.textContent = v;
                else if (k === 'class') n.className = v;
                else n.setAttribute(k, v);
            }
            [].concat(children).forEach(c => c && n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c));
            return n;
        };

        function badge(tile) {
            const b = el('div', {
                class: 'ff-badge ff-c-' + (tile.status || 'info')
            });
            if (tile.type === 'check') b.appendChild(el('i', {
                class: 'bi ' + (tile.value ? 'bi-check-lg' : 'bi-x-lg')
            }));
            else b.textContent = tile.display ?? '-';
            return b;
        }

        function tileNode(tile) {
            const more = el('div', {
                class: 'ff-more'
            });
            if (tile.details) {
                const a = el('a', {
                    href: '#',
                    text: 'View Details'
                });
                a.addEventListener('click', e => {
                    e.preventDefault();
                    e.stopPropagation();
                    showDetails(tile.details);
                });
                more.appendChild(a);
            }
            more.appendChild(el('div', {
                text: tile.description || ''
            }));
            const t = el('div', {
                class: 'ff-tile',
                tabindex: '0'
            }, [
                el('div', {
                    class: 'ff-tile-top'
                }, [el('div', {
                    class: 'ff-label',
                    text: tile.label
                }), badge(tile)]),
                more
            ]);
            const toggle = () => t.classList.toggle('open');
            t.addEventListener('click', toggle);
            t.addEventListener('keydown', e => {
                if (e.key === 'Enter') toggle();
            });
            return t;
        }

        function render(data) {
            const body = document.getElementById('ffBody');
            body.innerHTML = '';
            document.getElementById('ffModalTitle').textContent =
                'Feedforward - ' + (data.appraisee.name || '') + ' (' + data.appraisee.id + ')';

            body.appendChild(el('p', {
                class: 'ff-intro'
            }, [
                'Feedforward provides a comprehensive overview of one\'s performance across key organizational priorities for the appraisal period ',
                el('b', {
                    text: data.period.label
                }),
                '. Data shown as of ' + data.generated_at + '. Click any tile for more information.'
            ]));


            const expandBtn = el('a', {
                href: '#',
                role: 'button',
                class: 'btn btn-outline-secondary btn-sm ms-auto'
            }, ['Expand All ', el('i', {
                class: 'bi bi-arrows-angle-expand'
            })]);
            const legend = el('div', {
                class: 'ff-legend'
            }, [
                el('span', {}, [el('i', {
                    class: 'ff-c-success'
                }), 'Compliant/Complete']),
                el('span', {}, [el('i', {
                    class: 'ff-c-warning'
                }), 'In Progress']),
                el('span', {}, [el('i', {
                    class: 'ff-c-danger'
                }), 'Non-Compliant/Incomplete']),
                el('span', {}, [el('i', {
                    class: 'ff-c-info'
                }), 'Current Count/Status']),
                expandBtn
            ]);
            body.appendChild(legend);

            const grid = el('div', {
                class: 'ff-grid'
            });
            data.categories.forEach(cat => {
                const col = el('div', {
                    class: 'ff-col'
                }, [
                    el('div', {
                        class: 'ff-col-head'
                    }, [cat.title, el('span', {
                        class: 'ff-info',
                        title: cat.info,
                        text: 'i'
                    })])
                ]);
                cat.tiles.forEach(t => col.appendChild(tileNode(t)));
                grid.appendChild(col);
            });
            body.appendChild(grid);

            let expanded = false;
            expandBtn.addEventListener('click', e => {
                e.preventDefault();
                expanded = !expanded;
                grid.querySelectorAll('.ff-tile').forEach(t => t.classList.toggle('open', expanded));
                expandBtn.firstChild.textContent = expanded ? 'Collapse All ' : 'Expand All ';
                expandBtn.lastChild.className = 'bi ' + (expanded ? 'bi-arrows-angle-contract' : 'bi-arrows-angle-expand');
            });
        }

        function showDetails(d) {
            document.getElementById('ffDetTitle').textContent = d.title;
            document.getElementById('ffDetSub').textContent = d.subtitle || '';
            const head = document.getElementById('ffDetHead'),
                tbody = document.getElementById('ffDetBody');
            head.innerHTML = '';
            tbody.innerHTML = '';
            const g = d.header_group;
            if (g) {
                // Row 1: group label over its columns; other columns span both header rows
                const r1 = el('tr'),
                    r2 = el('tr');
                d.columns.forEach((c, i) => {
                    if (i === g.from) r1.appendChild(el('th', {
                        colspan: g.span,
                        class: 'ff-group',
                        text: g.label
                    }));
                    if (i >= g.from && i < g.from + g.span) r2.appendChild(el('th', {
                        text: c
                    }));
                    else r1.appendChild(el('th', {
                        rowspan: 2,
                        text: c
                    }));
                });
                head.appendChild(r1);
                head.appendChild(r2);
            } else {
                head.appendChild(el('tr', {}, d.columns.map(c => el('th', {
                    text: c
                }))));
            }
            if (!d.rows.length) tbody.appendChild(el('tr', {}, [el('td', {
                colspan: d.columns.length,
                class: 'text-center text-muted',
                text: 'No records found.'
            })]));
            d.rows.forEach((r, i) => tbody.appendChild(el('tr', {
                    style: i % 2 === 0 ? 'background:#ececec' : '',
                    class: d.total_last_row && i === d.rows.length - 1 ? 'fw-bold' : ''
                },
                r.map(c => {
                    if (c && typeof c === 'object' && c.link) return el('td', {}, [el('a', {
                        href: c.link,
                        target: '_blank',
                        rel: 'noopener',
                        text: c.text || 'View'
                    })]);
                    return el('td', {
                        text: c === null || c === undefined ? '-' : String(c)
                    });
                }))));
            document.getElementById('ffOverlay').classList.add('show');
        }
        const hideDetails = () => document.getElementById('ffOverlay').classList.remove('show');

        function open(goalsheetid) {
            modal = modal || new bootstrap.Modal(document.getElementById('ffModal'));
            hideDetails();
            const body = document.getElementById('ffBody');
            document.getElementById('ffModalTitle').textContent = 'Feedforward';
            body.innerHTML = '<div class="ff-loading"><div class="spinner-border text-primary"></div><p class="mt-3">Loading Feedforward…</p></div>';
            modal.show();
            current = goalsheetid;
            fetch(API + '?goalsheetid=' + encodeURIComponent(goalsheetid), {
                    credentials: 'same-origin'
                })
                .then(r => r.json())
                .then(data => {
                    if (current !== goalsheetid) return;
                    if (!data.success) throw new Error(data.message || 'Unable to load Feedforward.');
                    render(data);
                })
                .catch(err => {
                    body.innerHTML = '';
                    body.appendChild(el('div', {
                        class: 'alert alert-danger m-3',
                        text: err.message || 'Unable to load Feedforward. Please try again.'
                    }));
                });
        }

        document.addEventListener('click', e => {
            const trigger = e.target.closest('[data-feedforward-goalsheet]');
            if (trigger) {
                e.preventDefault();
                open(trigger.getAttribute('data-feedforward-goalsheet'));
            }
        });
        document.addEventListener('DOMContentLoaded', () => {
            document.getElementById('ffDetClose').addEventListener('click', e => {
                e.preventDefault();
                hideDetails();
            });
            document.getElementById('ffOverlay').addEventListener('click', e => {
                if (e.target.id === 'ffOverlay') hideDetails();
            });
        });
        // Escape closes the details panel first, not the whole modal
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && document.getElementById('ffOverlay')?.classList.contains('show')) {
                e.stopPropagation();
                e.preventDefault();
                hideDetails();
            }
        }, true);

        window.openFeedforward = open; // programmatic use: openFeedforward('GS123')
    })();
</script>