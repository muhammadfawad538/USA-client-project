# DigVault\_Implementation\_Plan

Prepared by Tron AI — Internal Team Document — Confidential

### Table of Contents

Layman’s Explanation

What the Client is Expecting

How the System Works

Tech Stack

Current State — Phase 1

Day 1 Actions

Phase 2a — G2G Fix, Security Hardening & Multi-Supplier Integration

Phase 2b — G2A Marketplace Sync

Phase 3a — Core E-Commerce Store Build

Phase 3b — Monetization and Subscription Layer

Testing Strategy

Error Handling Strategy

Key Constraints and Technical Notes

Order of Operations

### 1\. Layman’s Explanation

#### What is DigVault?

DigVault is an automated digital goods resale business. The owner purchases digital product licenses — game activation codes, gift card codes, eSIMs, software keys — from wholesale suppliers at low prices and sells them on consumer-facing marketplaces at a higher price. The difference between the wholesale cost and the retail price is the profit.

Think of it like a digital version of a trading company. A traditional trading company buys products from manufacturers cheaply and sells them in shops at a markup. DigVault does the same thing, except all the products are digital codes, everything happens in seconds, and the entire process is fully automated. No warehousing, no shipping, no manual purchasing.

#### How the Money Flows

Customer pays $25 for a game key on G2G marketplace | System automatically buys the same key from a wholesale supplier for $18 | System delivers the code to the customer instantly | DigVault keeps the $7 difference as profit

​

The business scales by having thousands of products listed across multiple marketplaces simultaneously. The more products, the more sales. The more suppliers, the better the pricing. The system runs 24/7 without anyone touching it.

#### Why Automation is Critical

Without automation, the owner would have to manually check a customer order, manually buy from a supplier, manually copy the code, and manually send it to the customer. At small volumes that works. At 50,000+ products across two marketplaces it is impossible. The entire value of this system is that it removes the human from every step between customer purchase and code delivery.

#### What Went Wrong with Phase 1

The original developer built the basic version of this system — one supplier (Relograde) connected to one marketplace (G2G). It mostly works but has two serious problems.

First, the products are not matching correctly. When Relograde’s catalog gets imported, the system is not correctly identifying which Relograde product corresponds to which G2G listing. A customer buying “FIFA 25 Xbox” might receive a code for the wrong region or the wrong platform. This breaks the business.

Second, a security gap caused the system to spend money twice for the same order. When G2G sends an order notification, it sometimes sends the same notification more than once — this is completely normal behavior for any API system. But the code had no protection against this. Each duplicate notification triggered another real purchase from Relograde. This caused a significant financial loss before it was caught.

These two problems are the first things to fix before building anything new.

### 2\. What the Client is Expecting

#### The Big Picture

The client, Mohamed Zaakir Ibrahim (DigVault), is building a fully automated digital goods business. He has been working on this for over two months with a previous developer with limited progress. He is frustrated and wants to see things working. He is investing in a complete system and expects it to run reliably with minimal manual intervention once built.

#### Specific Client Expectations

Reliability above all The client has already lost money due to a bug. His primary concern is a system that does not malfunction or lose money. Every component we build must be defensively written — assume things will go wrong and handle them gracefully.

Scale The system needs to handle 50,000 to 60,000+ live digital products across multiple suppliers. The catalog sync, pricing, and routing must work at this volume without breaking or hitting API limits.

Automation Once configured, the system should require minimal manual intervention. New products from suppliers should be imported automatically. Price changes should update automatically. Orders should fulfill automatically. Invoice downloads should happen automatically.

Two sales channels Products need to be listed on both G2G and G2A simultaneously, with independent pricing rules for each marketplace.

A branded storefront The client wants his own website (digvault.net) that looks and functions like Loaded.com — a clean, fast, professional gaming storefront where customers can buy directly from DigVault rather than through a third-party marketplace. This removes marketplace fees and builds brand recognition.

Safety and trust The client has explicitly called safety his biggest selling point. The website needs to signal trust to customers — secure checkout, anti-fraud measures, visible support, and a clear refund policy.

Premium features on the website The client wants gift cards, subscription membership tiers with perks, and a loyalty coin system — all designed around the DV Phoenix brand (dark purple and gold).

#### What the Client Does NOT Want

A system that requires manual order processing

A website that looks like a generic WooCommerce template

Any scope overlap with the previous developer’s failed work — we are taking over cleanly

Surprises on cost — any out-of-scope work must be flagged before it is built

### 3\. How the System Works

#### System Architecture Overview

┌─────────────────────────────────────────────────────────────┐ │ SALES CHANNELS │ │ G2G Marketplace G2A Marketplace │ │ (Phase 1 + 2a) (Phase 2b) │ └──────────────────────┬──────────────────────────────────────┘ │ Customer places order │ Marketplace sends webhook notification ▼ ┌─────────────────────────────────────────────────────────────┐ │ LARAVEL MIDDLEWARE (Core System) │ │ │ │ 1. Webhook received and logged │ │ 2. Idempotency check — already processed? Skip if yes │ │ 3. Routing Engine — cheapest supplier with stock? │ │ 4. Purchase placed with selected supplier API │ │ 5. Product code received from supplier │ │ 6. Code delivered back to customer on marketplace │ │ 7. Invoice downloaded and stored in dashboard │ └──────────────────────┬──────────────────────────────────────┘ │ ┌─────────────────┼──────────────────────┐ ▼ ▼ ▼ Relograde Zendit IO Reloadly (existing) (Gift Cards, (Gift Cards) eSIM, Telecom) ▼ ▼ ▼ Keybin CodesWholesale Brolexy (CD Keys, (Gift Cards, (B2B Game Keys) Game Keys, Verified) Software)

​

#### The Catalog Sync Flow

Separately from order processing, the system continuously syncs product catalogs from all suppliers:

Supplier API (catalog endpoint) | Background sync job runs on schedule | Products filtered (by category, quality, rating, type) | Products imported into unified local database | Routing engine compares prices across suppliers for same product | Lowest-cost version listed on G2G and G2A storefronts | Listings updated automatically when prices change

​

#### Phase 3 — Adding the Proprietary Storefront

In Phase 3, a WooCommerce website is added as a third sales channel. The website connects to the same middleware system so products, pricing, and fulfillment all flow through the same backend.

Customer visits digvault.net | Browses 50,000+ products on WooCommerce store | Purchases with PayPal / Stripe / Apple Pay / Google Pay | Order triggers the same middleware fulfillment pipeline | Code delivered instantly to customer account

​

### 4\. Tech Stack

| 
Layer

 | 

Technology

 | 

Purpose

 |
| --- | --- | --- |
| 

Backend

 | 

Laravel (PHP)

 | 

Core middleware, API integrations, job scheduling, webhook handling

 |
| 

Database

 | 

MySQL

 | 

Product catalog, order history, supplier data, settings

 |
| 

Queue / Jobs

 | 

Laravel Queue (Redis or database driver)

 | 

Async supplier sync, batch updates, delayed invoice downloads

 |
| 

Phase 3 Frontend

 | 

WordPress + WooCommerce

 | 

Consumer-facing storefront

 |
| 

Web Server

 | 

Nginx or Apache on VPS

 | 

Application serving

 |
| 

Staging

 | 

Separate VPS environment

 | 

All Phase 2 development and testing

 |
| 

Sales Channels

 | 

G2G, G2A

 | 

Third-party consumer marketplaces

 |
| 

Payment (Phase 3)

 | 

PayPal, Stripe, Apple Pay, Google Pay

 | 

Customer-facing checkout

 |

### 5\. Current State — Phase 1

#### What Was Built

Phase 1 established the core automation between G2G and Relograde. The codebase is structured in Laravel and is generally well-written. The sync jobs, pricing logic, and logging are solid — the previous developer understood the business logic even if the output was not fully functional.

Key files and components:

| 
Component

 | 

Description

 |
| --- | --- |
| 

G2GProductMapping.php

 | 

Maps Relograde products to G2G listings — this is where the matching bug lives

 |
| 

RelogradeService.php

 | 

API client for Relograde — handles catalog sync and order placement

 |
| 

G2GService.php

 | 

API client for G2G — handles listing management and webhook verification

 |
| 

Webhook Controller

 | 

Receives and processes G2G order event webhooks

 |
| 

Sync Jobs

 | 

Background jobs pulling Relograde catalog, updating prices, managing listings

 |
| 

Admin Dashboard

 | 

Web UI for managing listings, orders, pricing markup, and settings

 |

> The Services folder containing
> 
> RelogradeService.php
> 
> and
> 
> G2GService.php
> 
> was missing from a previous codebase zip. Confirm these files are included when getting access.

#### Known Critical Issues

Issue 1 — G2G Product Matching Failure (Priority 1)

Products imported from Relograde are not mapping correctly to G2G listings. Product names, regions, platforms, and key types are mismatching. A customer buying a product on G2G may receive the wrong item or the listing may fail to match entirely. This is the primary issue making the system non-functional and must be resolved first.

Root cause hypothesis: the mapping logic in

G2GProductMapping.php

is using insufficient normalization when comparing Relograde product titles and attributes to G2G listing fields. Investigation will confirm.

Issue 2 — Double-Spend Webhook Vulnerability (Priority 1)

The webhook handler processes incoming G2G order events without any idempotency guard. Webhooks are frequently delivered more than once due to retries and network issues — this is standard API behavior. Each duplicate delivery triggers a new purchase against Relograde. The existing lock in the code protects only the database write, not the Relograde purchase step. This caused a significant wallet drain.

Issue 3 — Hardcoded Webhook Secret (Security)

An older version of the webhook file contains the G2G webhook secret and URL hardcoded in plain text. This must be treated as exposed. Rotate immediately and move to environment settings.

### 6\. Day 1 — Before Writing Any Code

Complete these immediately upon receiving access. Do not begin development until done.

Security: - Rotate the G2G webhook secret on G2G’s developer settings and update in

.env

\- Rotate the Relograde API key and update in

.env

\- Search the codebase for any other hardcoded credentials and move to environment settings - Delete the dead duplicate job file

Environment: - Confirm staging server is accessible via SSH - Clone full codebase to staging — confirm Services folder is present - Run migrations and confirm database schema is intact - Verify the application runs without errors on staging - Confirm

.env

file has all required keys populated

Orientation: - Read

G2GProductMapping.php

to understand the current mapping approach - Read the webhook controller end-to-end to understand the order flow - Review existing sync jobs to understand the pattern before building new supplier services

### 7\. Phase 2a — G2G Fix, Security Hardening & Multi-Supplier Integration

> All Phase 2 development happens on staging. Nothing goes to the live server until staging is fully tested and the client has signed off.

#### Step 1 — G2G Product Matching Fix

Do this before anything else.

Goal: products from Relograde must match correctly and consistently to their corresponding G2G listings across title, region, platform, and key type.

Investigation approach: - Pull a sample of mismatched products from the admin dashboard - Trace each mismatch through

G2GProductMapping.php

to identify where the logic breaks - Common culprits: inconsistent title formatting, missing region normalization, platform identifier mismatches (e.g. Relograde uses “Xbox One” while G2G expects “XB1”), key type confusion

Fix approach: - Implement normalized string matching — strip special characters, standardize region names, standardize platform identifiers before comparing - Add fuzzy matching as a fallback for near-matches with confidence scoring - Build a manual override mapping table in the admin dashboard for products that cannot be auto-matched - Log all unmatched products clearly so they can be reviewed

Verification: - Test with a sample of 50+ products end-to-end on staging - Confirm product name, region, platform, and key type all match correctly on the G2G listing - Get client confirmation before moving to Step 2

> If the mismatch requires a fundamental rebuild of the catalog mapping architecture rather than targeted corrections, flag this before proceeding. Scope changes must be agreed in writing.

#### Step 2 — Security Hardening

Idempotency guard: - Add a

webhook\_events

table:

event\_id

,

marketplace

,

processed\_at

,

status

\- On every incoming webhook, check this table for the event ID — if found, return 200 and exit - If not found, insert the record and proceed - Wrap the purchase and the record write in a database transaction

Webhook secret and URL: - Move the G2G webhook secret to the settings table, loaded dynamically — not from a constant or config file

Dead code: - Delete the duplicate job file - Search for other dead or commented-out code blocks

Full security review: - Review all other webhook handlers and API clients for the same idempotency gap - Check all database queries for injection risks - Verify all API keys are environment-loaded - Check authentication on admin routes

#### Step 3 — Supplier Service Architecture

Before building individual integrations, establish the shared architecture all suppliers will follow.

Each supplier service class implements: -

getCatalog()

— fetch and return normalized product listings -

getProductById($supplierId)

— fetch a single product with current price and stock -

placeOrder($product, $quantity)

— place a purchase and return the product code -

checkBalance()

— return current API wallet balance -

getInvoices($dateFrom, $dateTo)

— fetch invoices for a date range

Unified product schema in the database:

| 
Field

 | 

Description

 |
| --- | --- |
| 

unified\_product\_id

 | 

Internal ID linking the same product across all suppliers

 |
| 

product\_name\_normalized

 | 

Cleaned, standardized product name

 |
| 

platform

 | 

PC / PlayStation / Xbox / Nintendo / etc.

 |
| 

region

 | 

Global / US / EU / etc.

 |
| 

product\_type

 | 

Gift Card / Game Key / eSIM / Software

 |
| 

supplier\_id

 | 

Which supplier this record belongs to

 |
| 

supplier\_sku

 | 

Supplier’s own product identifier

 |
| 

cost\_price

 | 

Current wholesale cost

 |
| 

stock\_available

 | 

Boolean or quantity

 |
| 

last\_synced\_at

 | 

Timestamp of last successful sync

 |

#### Step 4 — Individual Supplier Integrations

Build each supplier following the shared architecture. Use

RelogradeService.php

as the structural reference.

##### Zendit IO

Catalog: 15,000 to 20,000 products Allowed categories: Digital Gift Cards, eSIM, Mobile Top-Ups only

Implementation notes: - Filter on the

GET /offers/catalog

endpoint using category attributes before importing — do not pull everything and filter in-code - Telecom orders require a special data flow: when a G2G order comes in for a telecom product, extract the customer phone number from the G2G order and pass it as a parameter to the Zendit fulfillment call. Without the phone number, Zendit cannot fulfill the order. This is mandatory. - Testing mode available — use it

G2G telecom order received | Extract customer phone number from G2G order fields | Call Zendit fulfillment API with product ID + phone number | Zendit delivers top-up to customer's phone directly | Confirm delivery and update G2G order status

​

API Docs: [https://developers.zendit.io/api/](https://developers.zendit.io/api/) Main URL: [https://zendit.io/](https://zendit.io/)

##### Reloadly

Catalog: 14,000+ Gift Cards — full catalog import

Implementation notes: - Pull complete gift card catalog via the Developer Tools API - Handle currency conversion where prices are not in USD - Sandbox available — use it for all testing

API Docs: [https://developers.reloadly.com/](https://developers.reloadly.com/) Main URL: [https://www.reloadly.com/](https://www.reloadly.com/)

##### Keybin

Catalog: 30,000+ Items — CD Keys and Pins only

Implementation notes: - Quality filter is mandatory: only import from merchants with 4.5 to 5.0 star rating AND a minimum of 100 completed orders - Product type filter: CD Keys and Pins only — exclude DLC, add-ons, and manual account top-ups - IP whitelisting required: submit the staging server IP to Keybin before building — without approval the integration will not connect - Implement the quality filter as a database-level check so that if a merchant’s rating drops below threshold their products are automatically paused

API Docs: [https://api.keybin.net/docs/](https://api.keybin.net/docs/) Main URL: [https://keybin.net/](https://keybin.net/)

##### CodesWholesale

Catalog: 40,000 products from 200 vetted suppliers Allowed: Gift Cards, Game Keys, Software — code-based items only Excluded: DLC, add-ons, subscriptions, manual account top-ups

Implementation notes: - Only pull from the 200 pre-vetted suppliers - Postback URL listener is required: build a webhook endpoint on our side that CodesWholesale calls when risk parameters change for a product or supplier. When triggered, automatically pause all imports and fulfillment for the affected SKU and flag it in the admin dashboard for manual review. This is part of the integration spec, not optional.

CodesWholesale detects risk change for a SKU | Calls our postback URL with risk payload | System logs the event | System pauses imports and fulfillment for affected SKU | Admin dashboard flags SKU for manual review | Admin clears and re-enables when satisfied

​

API Docs: [https://codeswholesale.com/documentation/](https://codeswholesale.com/documentation/) Main URL: [https://codeswholesale.com/](https://codeswholesale.com/)

##### Brolexy

Catalog: 1,000 products — full catalog sync via REST API Notes: Verified B2B seller working directly with original distributors. High reliability.

API Docs: [https://dev.brolexy.com/docs/](https://dev.brolexy.com/docs/) Main URL: [https://brolexy.com/](https://brolexy.com/)

#### Step 5 — Intelligent Least-Cost Routing Engine

What it does: When a customer places an order on G2G or G2A, the routing engine checks all suppliers carrying that product and selects the cheapest one with stock. When syncing the catalog to the marketplaces, if the same product exists across multiple suppliers, only one listing is created — from the cheapest source.

Database structure: -

supplier\_product\_prices

table: stores each supplier’s current price and stock status per unified product - Indexed on

unified\_product\_id

and

cost\_price

for fast lookups

Routing query:

SELECT supplier\_id, cost\_price FROM supplier\_product\_prices WHERE unified\_product\_id \= :id AND stock\_available \= true ORDER BY cost\_price ASC LIMIT 1

​

Edge cases to handle: - All suppliers out of stock: mark listing as out of stock, alert admin - Supplier API fails mid-order: fall back to next cheapest, log the failure - Price tie: prefer supplier with higher historical reliability - Stock drops to zero during a sale: retry with next cheapest automatically

#### Step 6 — Continuous Batch Updating

Laravel scheduled jobs running at staggered intervals per supplier

Use delta or incremental sync where the API supports it — fall back to full sync on a slower schedule

Queue worker processes sync jobs asynchronously

Rate limit tracking per supplier: hold before making a request if approaching the limit

Auto-import new supplier products and list on marketplace automatically

#### Step 7 — Invoice Management

Requirements: - Auto-download invoices from G2G and all suppliers into the dashboard - Handle delayed G2G invoices: some arrive days after the order — poll and download when available - Filter by date range, by marketplace, by supplier - Download to local machine from dashboard

Database table:

invoices

with fields:

source

,

order\_id

,

invoice\_date

,

amount

,

file\_path

,

status

(pending / downloaded)

#### Step 8 — Dashboard and Automation Updates

G2G price architecture module: - Per-supplier markup settings - Per-product price overrides - Global margin floor — never list below minimum profit

Automated customer message: - Configurable confirmation message sent to G2G customer after order fulfillment - Template manageable from admin dashboard

### 8\. Phase 2b — G2A Marketplace Sync

G2A is a large consumer gaming marketplace. Adding it as a second sales channel doubles potential reach. The same products listed on G2G are listed on G2A with independent pricing.

> G2A has no sandbox environment. All testing is on the live API. Start with 10 to 20 products, verify end-to-end, then scale.

Deliverables:

Separate price architecture module for G2A (independent of G2G pricing)

Full product catalog sync to G2A seller account via G2A Products Import API

G2A order webhook handler with idempotency from day one

End-to-end order flow testing on live environment

G2A invoices integrated into the existing invoice management system

Testing plan: 1. List 10 to 20 products on G2A 2. Place test orders and verify fulfillment end-to-end 3. Simulate duplicate webhook — confirm idempotency works 4. Verify pricing is applying G2A-specific markup correctly 5. Scale to full catalog after verification

G2A Seller account: [https://www.g2a.com/](https://www.g2a.com/) G2A Products Import API: [https://www.g2a.com/products-import-api](https://www.g2a.com/products-import-api)

### 9\. Phase 3a — Core E-Commerce Store Build

Phase 3 gives DigVault its own branded storefront at digvault.net. This reduces reliance on third-party marketplace fees and builds brand identity. The Phase 3 website will eventually connect to the Phase 2 middleware for product listings and order fulfillment — this integration is scoped separately after the website is stable.

Environment: staging first, then migrate to client VPS after Phase 2 is stable

#### Design and Brand Standards

Reference: Loaded.com — study their layout, navigation, product cards, checkout, and trust signals before designing anything

Brand: DV Phoenix logo (do not redesign), dark purple primary (#2B1A69), burnished gold accent (#B8942A), dark background

Media: high-resolution product images and video, 4K asset support with CDN delivery

Mobile-first: optimized checkout on mobile, Apple Pay and Google Pay prominently available

Performance: target under 3 seconds page load — optimize images, minimize plugins, use caching

#### Plugin Stack

| 
Plugin

 | 

Purpose

 | 

Cost

 |
| --- | --- | --- |
| 

WooCommerce

 | 

Core e-commerce

 | 

Free

 |
| 

WooCommerce Subscriptions

 | 

Membership billing

 | 

~$239/yr — client purchases

 |
| 

Gift card plugin

 | 

DV Gold gift card system

 | 

~$79/yr — client purchases

 |
| 

Points and Rewards plugin or custom

 | 

DV Gold loyalty coins

 | 

TBD

 |
| 

WooCommerce Stripe Gateway

 | 

Stripe, Apple Pay, Google Pay

 | 

Free

 |
| 

WooCommerce PayPal Payments

 | 

PayPal checkout

 | 

Free

 |
| 

Caching plugin

 | 

Page speed

 | 

TBD

 |
| 

SEO plugin

 | 

On-page optimization

 | 

Free tier

 |

#### Core Deliverables

Homepage: hero banner, best sellers, deals, new releases, membership teaser, social proof, footer

Navigation: PC, PlayStation, Xbox, Nintendo (with sub-categories), Gift Cards, eSIMs, Software, Deals, Pre-Order, Account

Product pages: cover art, platform badge, region, key type, price, add to cart, description, related products

Checkout: PayPal active day one, Stripe ready and activated when client provides keys, Apple Pay and Google Pay via Stripe, guest and logged-in checkout

Customer accounts: register, login, order history, digital library (basic), account preferences

Support and trust: ticket submission form, refund policy page, terms and conditions, privacy policy, secure checkout indicators

### 10\. Phase 3b — Monetization and Subscription Layer

#### DV Gold Gift Cards

Three denomination tiers (amounts confirmed in client documentation)

Dark purple and gold DV Phoenix branded design

Purchasable as a gift or for personal use

Codes delivered by email on purchase

Redeemable at checkout against any product

#### Subscription Membership Tiers

Three recurring membership tiers providing escalating perks (exact names, pricing, and perks confirmed in client documentation).

General structure: - Tier 1: flat discount on all products, standard support priority, branded account badge - Tier 2: higher discount, instant automated order dispatch, early pre-order queue access, priority support - Tier 3: maximum discount, VIP support line, exclusive access features

Technical implementation: - WooCommerce Subscriptions handles recurring billing - Custom role assigned per active tier - Discount applied at checkout based on role - Expired subscriptions immediately downgrade the account - Admin dashboard shows subscribers, revenue, and churn by tier

#### DV Gold Loyalty Coins

Customers earn coins on every purchase (rate configurable by admin)

Coins displayed in customer account

Redeemable at checkout as a discount

Bonus coins for: first purchase, account verification, referrals, purchase milestones

Admin controls: earn rate, expiry, manual issuance

#### Pre-Order Module

Customers pre-order products before release date

Payment taken at pre-order time

Order auto-fulfills when product becomes available in supplier catalog

Pre-order queue in admin dashboard

Higher membership tiers get early queue access

> Keybin API integration for pre-orders scoped separately once Keybin API documentation is reviewed.

### 11\. Testing Strategy

#### Phase 2 Tests

| 
Test

 | 

Method

 |
| --- | --- |
| 

G2G product matching

 | 

50+ sample products traced end-to-end, verified on G2G listing

 |
| 

Idempotency guard

 | 

Simulate duplicate webhook delivery — confirm only one Relograde purchase fires

 |
| 

Each supplier catalog sync

 | 

Verify correct products imported, all filters applied, quality thresholds enforced

 |
| 

Routing engine

 | 

Two suppliers with known prices for same product — verify cheapest is selected

 |
| 

End-to-end order on staging

 | 

Real G2G order traced through to code delivery

 |
| 

Invoice download

 | 

Verify immediate and delayed invoices download correctly

 |
| 

G2A product sync

 | 

20 products listed, verified on G2A storefront

 |
| 

G2A order fulfillment

 | 

Real G2A order placed and fulfilled end-to-end

 |
| 

CodesWholesale postback

 | 

Trigger test risk notification — verify affected SKUs pause automatically

 |

#### Phase 3 Tests

| 
Test

 | 

Method

 |
| --- | --- |
| 

Cross-browser

 | 

Chrome, Firefox, Safari, Edge on desktop and mobile

 |
| 

Checkout flows

 | 

Complete purchases via PayPal, Stripe, Apple Pay, Google Pay

 |
| 

Subscription billing

 | 

Subscribe, renew, cancel — verify role changes and discounts apply

 |
| 

Gift card purchase and redemption

 | 

Buy card, redeem at checkout, verify balance deducted

 |
| 

Mobile responsiveness

 | 

iPhone, Android, multiple screen sizes

 |
| 

Page speed

 | 

Lighthouse and GTmetrix — target under 3 seconds on 4G

 |
| 

Customer account

 | 

Register, login, order history, loyalty coin balance, redemption

 |

### 12\. Error Handling Strategy

Real money flows through every order. Every failure must be caught, logged, and handled — never silently swallowed.

Webhook failures: - Log every incoming webhook to the database before processing anything - Failed processing: mark webhook as failed with full error details - All errors must be loggable and alertable

Supplier API failures: - If selected supplier returns an error: automatically fall back to next cheapest supplier - If all suppliers fail: mark order as pending, alert admin, do not charge customer until resolved - Log all API errors with full request and response payloads

Out of stock: - If product goes out of stock across all suppliers: automatically unpublish listing on G2G and G2A - Alert admin when this happens - Re-publish automatically when stock returns

Catalog sync failures: - If a supplier API is down during sync: log failure and retry on next scheduled run - Never modify existing product data on a failed sync — only update on successful response

Rate limiting: - Track request counts per supplier - Pause requests when approaching limit, resume after reset window - Never fire simultaneous batch requests at a supplier API

Admin alerts to implement: - Failed orders - Out-of-stock situations across all suppliers - Supplier API outages beyond a threshold duration - CodesWholesale risk score notifications - Any wallet balance falling below a configurable minimum threshold

### 13\. Key Constraints and Technical Notes

| 
Item

 | 

Detail

 |
| --- | --- |
| 

Staging mandatory for Phase 2

 | 

Nothing touches the live server until staging is verified and client has signed off

 |
| 

No G2A sandbox

 | 

All G2A testing is on the live API — start with 10 to 20 products, verify, then scale

 |
| 

Keybin IP whitelisting

 | 

Submit the staging server IP to Keybin before building — without this the integration will not connect

 |
| 

Zendit telecom phone extraction

 | 

Mandatory data flow — customer phone must be extracted from G2G and passed to Zendit for all telecom orders

 |
| 

CodesWholesale postback listener

 | 

Risk Score integration is part of the spec — not optional

 |
| 

Services folder

 | 

RelogradeService.php

and

G2GService.php

were missing from a previous zip — confirm before starting

 |
| 

Existing codebase is solid

 | 

Sync jobs, pricing logic, and logging are well-built — build on the existing architecture

 |
| 

Phase 3 connects to Phase 2 backend

 | 

The WooCommerce site will pull products and trigger fulfillment via the same middleware — design Phase 3 API endpoints with this in mind from the start

 |
| 

DV Phoenix logo is fixed

 | 

Do not redesign it. All Phase 3 design must work around this brand asset

 |
| 

Live G2G system must not be disturbed

 | 

Fix and build on staging — the live system is already running, even if buggy

 |

### 14\. Order of Operations

#### Phase 2a

Obtain full codebase access — confirm Services folder is present

Rotate G2G webhook secret and Relograde API key

Set up and verify staging environment

Read through codebase — understand existing patterns before writing anything

Investigate and fix G2G product matching issue

Get client confirmation on a test match before moving on

Implement idempotency guard on webhook handler

Move hardcoded secrets to environment settings

Remove dead code, run full security review

Submit staging server IP to Keybin for whitelisting

Build supplier service classes in order: Reloadly (sandbox available), Zendit, Keybin, CodesWholesale, Brolexy

Build routing engine across all suppliers

Build continuous batch updating

Build invoice management system

Build G2G price architecture module and automated customer message

Full end-to-end test on staging

Client sign-off on Phase 2a

#### Phase 2b

Build G2A price architecture module

Build G2A product catalog sync

Build G2A order webhook handler with idempotency

Test with 10 to 20 products on live G2A — verify end-to-end

Scale to full catalog

Client sign-off on Phase 2b

Migrate Phase 2 to live server

#### Phase 3a

Set up WordPress and WooCommerce on staging

Install and configure plugin stack

Build custom DigVault theme

Build all page templates and navigation

Configure checkout with PayPal and Stripe

Build customer account section

Build support and legal pages

Full QA — cross-browser, mobile, checkout, speed

Client sign-off on Phase 3a

#### Phase 3b

Build DV Gold gift card system

Build subscription tiers with WooCommerce Subscriptions

Build DV Gold loyalty coin system

Build pre-order module

Full QA on monetization features

Client sign-off on Phase 3b

Migrate Phase 3 to live server and domain

End of Implementation Plan — Tron AI — Confidential