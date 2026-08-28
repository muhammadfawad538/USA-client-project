@extends('layouts.admin')
@section('title', 'Sync Logs')
@section('content')
    <style>
        .log-modal-content {
            background: #ffffff;
            border-radius: 24px !important;
            box-shadow: 0 25px 60px rgba(15, 23, 42, 0.12) !important;
            border: 1px solid rgba(0, 0, 0, 0.03) !important;
        }

        .log-modal-header {
            padding: 28px 28px 12px 28px !important;
            border-bottom: none !important;
        }

        .log-icon-box {
            width: 52px;
            height: 52px;
            background: #fdf2f2;
            color: #dc3545;
            border-radius: 14px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            box-shadow: 0 8px 20px rgba(220, 53, 69, 0.05);
        }

        .log-widget-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 18px 20px;
            height: 100%;
            position: relative;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.01);
        }

        .log-widget-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            border-top-left-radius: 16px;
            border-bottom-left-radius: 16px;
            background: linear-gradient(to bottom, #0d6efd, #0284c7);
        }

        .widget-metric-card::before {
            background: linear-gradient(to bottom, #10b981, #059669);
        }

        .log-widget-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #94a3b8;
            font-weight: 700;
            display: block;
            margin-bottom: 8px;
        }

        .log-module-badge {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            background: rgba(13, 110, 253, 0.08);
            color: #0d6efd;
            padding: 4px 8px;
            border-radius: 6px;
            margin-right: 10px;
            border: 1px solid rgba(13, 110, 253, 0.1);
        }

        .metric-pill {
            font-size: 0.75rem;
            font-weight: 600;
            padding: 5px 10px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            border: 1px solid transparent;
        }

        .metric-total {
            background: #f8fafc;
            color: #475569;
            border-color: #e2e8f0;
        }

        .metric-new {
            background: #f0fdf4;
            color: #16a34a;
            border-color: #bbf7d0;
        }

        .metric-upd {
            background: #eff6ff;
            color: #2563eb;
            border-color: #bfdbfe;
        }

        .metric-fail {
            background: #fef2f2;
            color: #dc2626;
            border-color: #fecaca;
        }

        /* સેન્ટ્રલ નોડ પેનલ */
        .log-node-panel {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.005);
        }

        .node-time-title {
            font-size: 10px;
            text-transform: uppercase;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.5px;
            margin-bottom: 6px;
        }

        .node-time-value {
            font-family: SFMono-Regular, Consolas, monospace;
            font-size: 0.82rem;
            color: #334155;
            font-weight: 600;
        }

        /* ટર્મિનલ આઉટપુટ ગ્રીન સેક્શન */
        .log-output-box {
            padding: 12px 16px;
            border-radius: 10px;
            background: #f8fafc;
            border-left: 3px solid #cbd5e1;
            font-size: 0.85rem;
            font-weight: 500;
            color: #334155;
        }

        .output-success {
            border-left-color: #10b981;
            background: #f0fdf4;
            color: #14532d;
        }

        .output-failed {
            border-left-color: #ef4444;
            background: #fdf2f2;
            color: #7f1d1d;
        }

        /* સ્લીક પ્રો ડાર્ક પેલોડ વિન્ડો (image_389a1d.jpg એક્ઝેક્ટ મેચ) */
        .payload-terminal {
            background: #050b14 !important;
            color: #38bdf8 !important;
            /* નીઓન સાયન કલર */
            padding: 18px 20px !important;
            border-radius: 12px !important;
            font-family: 'Fira Code', Menlo, Monaco, Consolas, monospace !important;
            font-size: 0.82rem !important;
            line-height: 1.6 !important;
            border: 1px solid #1e293b !important;
            width: 100%;
        }

        .payload-terminal code {
            color: #38bdf8 !important;
        }

        /* સ્મૂધ સ્ક્રોલબાર ટર્મિનલ માટે */
        .payload-terminal::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }

        .payload-terminal::-webkit-scrollbar-track {
            background: #050b14;
        }

        .payload-terminal::-webkit-scrollbar-thumb {
            background: #1e293b;
            border-radius: 3px;
        }
    </style>

    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-clock-history',
            'title' => 'System Sync Logs',
            'subtitle' => 'Global Automation & Marketplace Synchronization History',
        ])

        <div class="table-responsive-custom mt-3">
            <table id="syncLogTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Provider</th>
                        <th>Sync Entity</th>
                        <th>Status</th>
                        <th>Started At</th>
                        <th>Completed At</th>
                        <th width="80" class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>

    <!-- પ્રીમિયમ કસ્ટમ મોડલ -->
    <div class="modal fade" id="syncLogModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content log-modal-content">
                <div class="modal-header border-0 log-modal-header">
                    <div class="d-flex align-items-center">
                        <div class="log-icon-box me-3">
                            <i class="bi bi-cpu"></i>
                        </div>
                        <div>
                            <h5 class="modal-title fw-bold text-dark mb-0" style="font-size: 1.15rem;">Sync Log Inspection
                            </h5>
                            <small class="text-muted" style="font-size: 0.78rem;">Detailed real-time system diagnostics
                                Overview</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body px-4 pb-4 pt-2" style="max-height: 80vh; overflow-y: auto;">
                    <div id="syncLogContent"></div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {
            window.syncLogTable = initModernDataTable({
                tableId: '#syncLogTable',
                ajax: {
                    url: "{{ route('admin.sync.logs.all.data') }}"
                },
                columns: [{
                        data: 'provider',
                        name: 'provider'
                    },
                    {
                        data: 'entity',
                        name: 'entity'
                    },
                    {
                        data: 'status',
                        name: 'status',
                        className: 'text-center'
                    },
                    {
                        data: 'started_at',
                        name: 'started_at'
                    },
                    {
                        data: 'completed_at',
                        name: 'completed_at'
                    },
                    {
                        data: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'text-center',
                    }
                ]
            });
        });

        $(document).on('click', '.viewLog', function() {
            let id = $(this).data('id');

            $.get("{{ route('admin.sync.logs.all.view', ':id') }}".replace(':id', id), function(res) {
                let formattedPayload = '';
                if (res.payload) {
                    try {
                        let parsedPayload = typeof res.payload === 'string' ? JSON.parse(res.payload) : res
                            .payload;
                        formattedPayload =
                            `<pre class="payload-terminal mb-0" style="max-height: 250px; overflow-y: auto;"><code>${JSON.stringify(parsedPayload, null, 4)}</code></pre>`;
                    } catch (e) {
                        formattedPayload =
                            `<pre class="payload-terminal mb-0"><code>${res.payload}</code></pre>`;
                    }
                } else {
                    formattedPayload =
                        `<div class="text-center text-muted py-3 bg-light rounded-3 w-100 fs-7 fw-medium"><i class="bi bi-slash-circle me-2"></i>No payload stream recorded for this operation.</div>`;
                }

                let statusBadge = '';
                if (res.status === 'success') {
                    statusBadge =
                        '<span class="badge bg-success-subtle text-success px-2.5 py-1 text-uppercase fw-bold" style="font-size: 10px; letter-spacing: 0.5px;">● Active Node</span>';
                } else {
                    statusBadge =
                        '<span class="badge bg-danger-subtle text-danger px-2.5 py-1 text-uppercase fw-bold" style="font-size: 10px; letter-spacing: 0.5px;">● Terminated</span>';
                }

                let outputClass = res.status === 'success' ? 'output-success' : 'output-failed';

                let html = `
                <!-- બ્લોક ૧: ગ્રેડિયન્ટ બાર ઇન્ફો કાર્ડ્સ -->
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="log-widget-card">
                            <span class="log-widget-label">Operation Scope</span>
                            <h4 class="fw-bold text-dark mb-0 d-flex align-items-center" style="font-size: 1.1rem; margin-top: 4px;">
                                <span class="log-module-badge">${res.provider}</span>
                                ${res.entity ? res.entity.replace('_', ' ').replace(/\b\w/g, c => c.toUpperCase()) : '-'}
                            </h4>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="log-widget-card widget-metric-card">
                            <span class="log-widget-label">Metrics Blueprint</span>
                            <div class="d-flex align-items-center gap-2 flex-wrap" style="margin-top: 6px;">
                                <span class="metric-pill metric-total">Total: ${res.total_count || 0}</span>
                                <span class="metric-pill metric-new">New: ${res.created_count || 0}</span>
                                <span class="metric-pill metric-upd">Upd: ${res.updated_count || 0}</span>
                                <span class="metric-pill metric-fail">Fail: ${res.failed_count || 0}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div class="d-flex align-items-center text-dark fw-bold" style="font-size: 0.85rem; color: #475569 !important;">
                            <i class="bi bi-diagram-3-fill me-2 text-muted"></i> Core Process Nodes
                        </div>
                        ${statusBadge}
                    </div>

                    <div class="log-node-panel">
                        <div class="row text-center g-2">
                            <div class="col-6 border-end" style="border-color: #f1f5f9 !important;">
                                <div class="node-time-title">● Thread Initialized</div>
                                <div class="node-time-value">${res.started_at ?? '-'}</div>
                            </div>
                            <div class="col-6">
                                <div class="node-time-title">● Thread Dispatched</div>
                                <div class="node-time-value">${res.completed_at ?? '-'}</div>
                            </div>
                        </div>
                        
                        <div class="mt-3 pt-3 border-top" style="border-color: #f1f5f9 !important;">
                            <div class="node-time-title mb-1.5">Console System Message</div>
                            <div class="log-output-box ${outputClass}">
                                ${res.message ?? 'No system response message logged.'}
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="d-flex align-items-center text-dark fw-bold mb-2" style="font-size: 0.85rem; color: #475569 !important;">
                        <i class="bi bi-braces me-2 text-muted"></i> Structured Stream Response
                    </div>
                    <div class="d-flex w-100">
                        ${formattedPayload}
                    </div>
                </div>
                `;

                $('#syncLogContent').html(html);
                $('#syncLogModal').modal('show');
            });
        });
    </script>
@endpush
