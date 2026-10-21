<div class="g2g-sidebar" id="g2gSidebar">
    <div class="g2g-sidebar-header">
        <div class="g2g-logo-box">
            <img src="{{ asset('images/web-app-manifest-192x192.png') }}" alt="Logo"
                style="width: 100%; height: 100%; object-fit: cover; border-radius: inherit;">
        </div>
        <div class="g2g-logo-text">
            <h5>DigVault</h5>
            <small>Automation Hub</small>
        </div>
    </div>

    <div class="g2g-menu-container">
        <div class="g2g-menu-label">Main</div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}"
            data-title="Dashboard">
            <a href="{{ route('admin.dashboard') }}" class="g2g-menu-link">
                <i class="bi bi-grid"></i>
                <span class="g2g-text">Dashboard</span>
            </a>
        </div>

        <div class="g2g-menu-label">Automation</div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.products.*') ? 'is-active' : '' }}"
            data-title="Products">
            <a href="{{ route('admin.products.index') }}" class="g2g-menu-link">
                <i class="bi bi-bag"></i>
                <span class="g2g-text">Products</span>
            </a>
        </div>

        <div class="g2g-menu-item {{ request()->routeIs('admin.orders.*') ? 'is-active' : '' }}" data-title="Supplier Purchases">
            <a href="{{ route('admin.orders.index') }}" class="g2g-menu-link">
                <i class="bi bi-cart-check"></i>
                <span class="g2g-text">Supplier Purchases</span>
            </a>
        </div>

        <div class="g2g-menu-label">Marketplaces</div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.g2g.offers.*') ? 'is-active' : '' }}"
            data-title="Marketplace Offers">
            <a href="{{ route('admin.g2g.offers.index') }}" class="g2g-menu-link">
                <i class="bi bi-tags"></i>
                <span class="g2g-text">Offers</span>
            </a>
        </div>

        <div class="g2g-menu-item {{ request()->routeIs('admin.g2g.orders.*') ? 'is-active' : '' }}"
            data-title="Marketplace Orders">
            <a href="{{ route('admin.g2g.orders.index') }}" class="g2g-menu-link">
                <i class="bi bi-receipt"></i>
                <span class="g2g-text">Marketplace Orders</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.marketplace.listings.*') ? 'is-active' : '' }}"
            data-title="Marketplace Listings">
            <a href="{{ route('admin.marketplace.listings.index') }}" class="g2g-menu-link">
                <i class="bi bi-shop-window"></i>
                <span class="g2g-text">Listings</span>
            </a>
        </div>

        <div class="g2g-menu-label">Storefront</div>
        {{-- What the shop spotlights. Edited by the client, not by a deploy. --}}
        <div class="g2g-menu-item {{ request()->routeIs('admin.banners.*') ? 'is-active' : '' }}"
            data-title="Banners">
            <a href="{{ route('admin.banners.index') }}" class="g2g-menu-link">
                <i class="bi bi-images"></i>
                <span class="g2g-text">Banners</span>
            </a>
        </div>
        {{-- Vault subscriptions, store credit and DV Gold -- read-only plus the
             manual corrections the ledgers already support. --}}
        <div class="g2g-menu-item {{ request()->routeIs('admin.subscriptions.*') ? 'is-active' : '' }}"
            data-title="Subscriptions">
            <a href="{{ route('admin.subscriptions.index') }}" class="g2g-menu-link">
                <i class="bi bi-gem"></i>
                <span class="g2g-text">Subscriptions</span>
            </a>
        </div>
        {{-- Customers asking for things we do not carry. Sits with the operational
             screens because it is a list somebody has to work through. --}}
        <div class="g2g-menu-item {{ request()->routeIs('admin.product-requests.*') ? 'is-active' : '' }}"
            data-title="Product Requests">
            <a href="{{ route('admin.product-requests.index') }}" class="g2g-menu-link">
                <i class="bi bi-inbox"></i>
                <span class="g2g-text">Product Requests</span>
            </a>
        </div>

        {{-- Three products sold together at one package price. --}}
        <div class="g2g-menu-item {{ request()->routeIs('admin.bundles.*') ? 'is-active' : '' }}"
            data-title="Bundles">
            <a href="{{ route('admin.bundles.index') }}" class="g2g-menu-link">
                <i class="bi bi-box-seam"></i>
                <span class="g2g-text">Bundles</span>
            </a>
        </div>

        <div class="g2g-menu-label">Other</div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.markup.rules.*') ? 'is-active' : '' }}"
            data-title="Markup Rules">
            <a href="{{ route('admin.markup.rules.index') }}" class="g2g-menu-link">
                <i class="bi bi-percent"></i>
                <span class="g2g-text">Markup Rules</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.invoices.*') ? 'is-active' : '' }}"
            data-title="Invoices">
            <a href="{{ route('admin.invoices.index') }}" class="g2g-menu-link">
                <i class="bi bi-receipt-cutoff"></i>
                <span class="g2g-text">Invoices</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.suppliers.status.*') ? 'is-active' : '' }}"
            data-title="Supplier Integrations">
            <a href="{{ route('admin.suppliers.status.index') }}" class="g2g-menu-link">
                <i class="bi bi-plug"></i>
                <span class="g2g-text">Integrations</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.alerts.*') ? 'is-active' : '' }}"
            data-title="Alerts">
            <a href="{{ route('admin.alerts.index') }}" class="g2g-menu-link">
                <i class="bi bi-exclamation-triangle"></i>
                <span class="g2g-text">Alerts</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.match.reviews.*') ? 'is-active' : '' }}"
            data-title="Match Reviews">
            <a href="{{ route('admin.match.reviews.index') }}" class="g2g-menu-link">
                <i class="bi bi-diagram-3"></i>
                <span class="g2g-text">Match Reviews</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.sync.logs.*') ? 'is-active' : '' }}"
            data-title="Sync Logs">
            <a href="{{ route('admin.sync.logs.index') }}" class="g2g-menu-link">
                <i class="bi bi-clock-history"></i>
                <span class="g2g-text">Sync Logs</span>
            </a>
        </div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.settings.*') ? 'is-active' : '' }}"
            data-title="Settings">
            <a href="{{ route('admin.settings.index') }}" class="g2g-menu-link">
                <i class="bi bi-gear"></i>
                <span class="g2g-text">Settings</span>
            </a>
        </div>
        <div class="g2g-menu-label">System</div>
        <div class="g2g-menu-item {{ request()->routeIs('admin.change.password') ? 'is-active' : '' }}"
            data-title="Change Password">
            <a href="{{ route('admin.change.password') }}" class="g2g-menu-link">
                <i class="bi bi-lock"></i>
                <span class="g2g-text">Change Password</span>
            </a>
        </div>
    </div>

    <div class="g2g-sidebar-footer">
        <div class="g2g-profile-box">
            <div class="g2g-avatar">
                {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
            </div>
            <div class="g2g-user-info">
                <span class="g2g-username">{{ auth()->user()->name }}</span>
                <span class="g2g-role">{{ auth()->user()?->accessLabel() ?? "Administrator" }}</span>
            </div>
            <a href="#" class="g2g-logout-btn" title="Logout"
                onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                <i class="bi bi-power"></i>
            </a>
        </div>
        <form id="logout-form" action="{{ route('admin.logout') }}" method="POST" style="display: none;">
            @csrf
        </form>
    </div>
</div>
