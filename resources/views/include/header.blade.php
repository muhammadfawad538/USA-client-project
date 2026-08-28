<header class="glass-animated-header">
    <div class="glass-header-container">
        <div class="glass-left-zone">
            <button type="button" id="toggleSidebar" class="glass-menu-btn" title="Toggle Menu">
                <i class="bi bi-grid-3x3-gap-fill"></i>
            </button>
            <div class="glass-branding">
                <span class="glass-main-title">Automation Hub</span>
                <span class="glass-tagline">Real-time Marketplace Sync</span>
            </div>
        </div>

        <div class="glass-right-zone">
            <div class="glass-status-pill">
                <span class="glass-pulse-dot"></span>
                <span class="glass-status-text">All Systems Operational</span>
            </div>

            {{--
                Alerts, surfaced where people look for them.

                The alert system already recorded low wallet balances, failed orders,
                supplier outages and new stock, but nothing showed them outside the
                Alerts screen, so nobody saw one unless they went looking. Counted
                live rather than cached: the number is small and being wrong about an
                unread alert is worse than the query.
            --}}
            @php($openAlerts = \App\Models\AdminAlert::active()->count())
            @php($criticalAlerts = \App\Models\AdminAlert::active()->critical()->count())

            <a href="{{ route('admin.alerts.index') }}" class="glass-bell" title="{{ $openAlerts ? $openAlerts.' open alert(s)' : 'No open alerts' }}">
                <i class="bi bi-bell{{ $openAlerts ? '-fill' : '' }}"></i>
                @if ($openAlerts)
                    <span class="glass-bell-badge {{ $criticalAlerts ? 'is-critical' : '' }}">{{ $openAlerts > 99 ? '99+' : $openAlerts }}</span>
                @endif
            </a>

            <div class="glass-profile-card">
                <div class="glass-avatar">
                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                </div>
                <div class="glass-user-details">
                    <span class="glass-username">{{ auth()->user()->name }}</span>
                    <span class="glass-role">{{ auth()->user()?->accessLabel() ?? "Root Admin" }}</span>
                </div>

                <form method="POST" action="{{ route('admin.logout') }}" class="m-0 border-start ps-2 ms-2">
                    @csrf
                    <button class="glass-logout-action" title="Exit Dashboard">
                        <i class="bi bi-box-arrow-right"></i>
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>
