# Dynamics 365 Business Central integration deployment

This directory contains the AL extension required by the BreMac POS integration with Microsoft Dynamics 365 Business Central.

For day-to-day configuration and operating behavior, see [the Business Central administrator guide](../../docs/BUSINESS_CENTRAL.md).

## Architecture

The integration uses:

- Business Central standard API v2.0 for items, customers, vendors, locations, purchase invoices, and posted sales invoices.
- The included BreMac custom API pages for location-filtered open Item Ledger Entries, item units of measure, customer location codes, and salespeople. API pages register automatically with the extension, so they survive environment rebuilds that drop manually published OData web services.
- The `BreMac POS Sales Integration` SOAP codeunit for atomic, location-aware sale posting and posted-invoice report rendering.
- Laravel's scheduler for continuous synchronization: a configurable delta sync fetches records changed since the last successful run, and a daily full sync reconciles everything else.
- Persistent POS-to-BC entity and location mappings for idempotency and branch-safe stock synchronization.

BC remains the system of record for product master data, customers, vendors, salespeople, and physical inventory. POS remains the point where cashiers finalize sales.

## Included AL objects

The `BreMacPOS` AL project contains:

- `BreMac POS Inventory Entries` API page (`posInventoryEntries`)
- `BreMac POS Item Units` API page (`posItemUnits`)
- `BreMac POS Item Barcodes` API page (`posItemBarcodes`, optional Item field 50190 `Bar Code No`)
- `BreMac POS Item Promotions` API page (`posItemPromotions`, optional custom Item fields 50109 and 50113)
- `BreMac POS Sales Prices` API page (`posSalesPrices`, legacy Sales Price table)
- `BreMac POS Price List Lines` API page (`posPriceListLines`, active sales price-list lines)
- `BreMac POS Customer Locations` API page (`posCustomerLocations`, including customer price group and bill-to customer number)
- `BreMac POS Locations` API page (`posLocations`, including the location's default Global Dimension 1)
- `BreMac POS Invoice Ledger` API page (`posCustomerInvoiceLedgers`, invoice Customer Ledger Entries with Amount, Remaining Amount, and Open)
- `BreMac POS Salespeople` API page (`posSalespeople`)
- `BreMac POS Integration` codeunit
- `BreMac POS Sales Integration` codeunit (SOAP; `PostSaleV4`, `PostSaleV5`, PDF, and reprint operations)
- `BreMac POS API` permission set

The extension deliberately ships no page extensions: AL allows only one page extension per target page per module, and host environments commonly customize the sales lists already. To show the POS cashier as a filterable **Sold By** column, add this field to the environment's existing Posted Sales Invoices page extension (or create one in the host app if none exists):

```al
addlast(Control1)
{
    field(BreMacSoldBy; Rec."Your Reference")
    {
        ApplicationArea = All;
        Caption = 'Sold By';
        ToolTip = 'Specifies the POS user who made the sale, carried on the document''s Your Reference field.';
    }
}
```

The extension uses object IDs 50600-50609 so it can be installed alongside customer customizations that occupy the common 50100-50549 range.

Version **1.19.8.0** exposes legacy Sales Price records and customer pricing
fields as read-only data. The price API's `salesTypeValue` is the underlying
BC enum value (0 customer, 1 customer price group, 2 all customers, 3 campaign;
extensions may add values). The extension also exposes active sales Price List
Line records and reports whether extended price calculation is enabled.
The optional pricing checkout applies supported rules but does not reproduce
all BC pricing customizations. With pricing checkout off, existing selling behavior remains unchanged. The
legacy price API refuses requests when extended price calculation is enabled,
rather than returning an incomplete set of active prices.

Version **1.19.9.0** accepts the optional per-invoice `customerKraPin` value
from POS and writes it to **Sales Header - VAT Registration No.** before the
invoice is posted. POS accepts exactly one leading letter, nine digits and one
trailing letter. The POS sale stores the PIN on the transaction, so changing a
customer does not change or reuse it on another invoice. Republish the
extension before using this field; without the sales codeunit, POS rejects a
sale with a KRA PIN rather than silently omitting it.

Version **1.19.10.0** reports unsupported item-gift and dated cash-gift
setups without preventing price and bonus snapshots from synchronizing.
Version **1.19.11.0** identifies the items with gift setup, so unrelated
items can use synchronized prices and bonuses at checkout. An item with gift
setup remains blocked even if its rule has expired; cash-gift rules and older
unscoped gift markers still block all priced checkout. Update POS first, keep
pricing checkout off during the upgrade, publish the extension, then
synchronize prices again.

Version **1.19.12.0** assigns an entered KRA PIN directly to the new sales
document instead of validating the field. This avoids the Sales Header field
validation path that can copy the invoice value back to the BC customer card.
The PIN remains on the POS sale and its BC sales invoice only. Publish this
extension version before using per-invoice KRA PIN capture.

The `2026_12_16_000001_create_bc_price_snapshots.php` migration and
snapshot service provide storage for validated legacy or extended prices, customer
contexts, default item prices and their VAT settings, item unit conversions, VAT/currency configuration
and optional bonus/gift setup. Default-off settings in the Business Central
integration settings control snapshot synchronization and pricing checkout.
Enable snapshot sync and run BC Sync before enabling pricing checkout.
Each successful price sync replaces the previous sales-price snapshot, including
deleted rows. If no sales price applies, the quote uses the BC item's normal
unit price from that snapshot. A failed sync retains the last successful snapshot
and reports a warning instead of assuming prices were deleted. Refresh open sale
screens after syncing price changes.
Do not treat the presence of this table as an enabled pricing feature.
The unfinished local resolver handles customer, customer-price-group and
all-customer legacy prices and a limited extended price-list subset, including
date, quantity, unit, currency and price-VAT conditions. Campaigns, custom
sources and extended line-discount rules are rejected rather than silently
ignored. A quote can use the snapshotted item price and bill-to discount
setting when no price row applies.
The internal POS quote adapter resolves customer, item and selected unit IDs
against the same business and rejects changed or invalid unit conversions.
It reports a failed latest price sync alongside the retained snapshot.
Authenticated web and mobile quote endpoints require the snapshot-sync
setting. `checkoutReady` is true only when the checkout gate, BC VAT setup and
guarded posting are available and no unsupported gift rule may affect the sale.
When the gate is enabled, web POS automatically refreshes the quote after sale
changes, applies prices and bonus quantities for cashier review, and the server
re-quotes before saving. The mobile client does not yet apply
quotes, so keep the shared checkout gate off until mobile checkout is integrated.
An authorized price editor may request a quote with `unit_price_override`,
expressed per selected unit before VAT. The quote returns the original
`calculatedUnitPrice` and recomputes VAT on the override. A user with
discount-edit permission can also quote a `line_discount_percent`; BC price
matching considers the percentage and rejects it when the selected price does
not allow line discounts.
The default-off checkout gate connects the validator to sale-line persistence
and stock changes. It re-quotes submitted prices, validates BC VAT amounts and
records the trusted bonus base quantity. Keep the gate off until both web and
mobile checkout paths and live BC posting have been verified.
If enabled experimentally, checkout rejects sales that may require unsupported
gifts rather than silently omitting them. This is not the final gift behavior.

The extension exposes the optional custom Item fields **Allow Bonus** and
**Gift** through `posItemPromotions`. The dated `Bonus Set up` table is read
with its item, entry, quantity range, bonus quantity, unit of measure and
effective dates. A zero upper quantity means no upper cap, and blank start/end
dates mean no date boundary. The POS quote grants a bonus only when the item
flag is on and the selected unit, quantity bracket and inclusive date range
match. A missing or inactive rule yields no bonus; bonus quantity affects stock
but not the charged sale amount. Empty bonus setup therefore leaves the sale
unchanged. Refresh the POS price snapshot after publishing promotion changes.
Reading the custom tables requires the BC integration user to have permission
to read them.

Item-gift and cash-gift rules are not yet supported. They do not prevent
price synchronization. Item-gift setup blocks its item at priced checkout;
cash-gift setup and unscoped gift markers block all priced checkout. The
pricing checkout remains default-off and is not ready for production until
gift handling and live BC posting are verified.

The guarded `PostSaleV8` operation accepts a separate bonus quantity and
includes it in BC stock and item tracking while preserving the charged line
amount. The posting path converts a saved BC bonus from base units and checks
the saved unit conversion in both POS and BC; unguarded posting is rejected.
BC also checks the resulting base quantity against the saved physical quantity,
including after the sales line is saved, rejecting rounding differences or
subscriber changes before posting.
The experimental guarded `PostSaleV8` operation accepts a separate bonus
quantity and includes it in BC stock and item tracking while preserving the
charged line amount. The posting path converts a saved BC bonus from base
units and uses the selected, BC-configured item unit of measure rather than
assuming `WHL`; it checks the saved unit conversion in both POS and BC.
Unguarded posting is rejected. BC also checks the resulting base quantity
against the saved physical quantity, including after the sales line is saved,
rejecting rounding differences or subscriber changes before posting.
The experimental checkout path can create these saved values, but remains
disabled. This operation has not been verified against a running BC system and
is not ready for use.

The API pages register automatically when the extension is installed, so they survive environment rebuilds that drop manually published OData web services. When the Operations Hub salespeople URL is left empty (recommended), POS reads salespeople from the `posSalespeople` API entity and only falls back to the standard v2.0 collection on servers running an older extension. If the configured inventory URL stops responding, POS automatically retries inventory reads through the extension API route and logs a warning.

The inventory API exposes open Item Ledger Entries with item number, location code, and remaining quantity. POS aggregates those entries by item and mapped location.

For barcode sync, install the ALProject3 extension containing Item field 50190 `Bar Code No` (`Code[100]`) and publish the updated BreMac POS extension before enabling **Sync BC item barcodes** in Operations Hub. The API reads the field dynamically without a hard ALProject3 dependency and reports a configuration error if the field is missing or has the wrong name or type. POS reads the complete barcode collection each sync, separately from standard item deltas; the BC item number remains the POS SKU. The integration account needs the updated `BreMac POS API` permission set. Leave the option off on BC environments that do not have this custom field.

The sales codeunit receives the sale as JSON through the SOAP `PostSaleV4` operation, or `PostSaleV5` for customer branch routing, and atomically creates, releases, and posts a location-aware Sales Order (ship + invoice) in one call. It also exposes `GetPostedInvoicePdf` (report-selection render), `GetPostedInvoicePdfV2` (render a specific report ID), and `GetPostedInvoicePdfV3` (render one of two report IDs depending on the customer's custom boolean `Registered` flag, resolved dynamically on the Customer table). When the sales codeunit web service is configured, POS invoice printing uses these report PDFs. Operations Hub can set a registered-customer report ID (e.g. 50100) and an unregistered-customer report ID (e.g. 50101).

Version **1.10.0.0** adds `GetVatConfiguration` and `PostSaleV6`. Publish before
enabling **Sync BC VAT and item taxes** in POS; it defaults off and requires
`2026_12_07_000003_add_bc_vat_sync.php`. Grant the updated permission set's
read access to **VAT Posting Setup**. Configuration exports item VAT product
groups, customer VAT business groups and the posting setup percentages.
POS imports Tax codes and VAT-inclusive prices (net 100 at 16% becomes 116).
The catalog defaults to LOCAL, while each sale uses its customer's group.
`PostSaleV6` accepts net prices only, sets **Prices Including VAT = No**, and
validates BC-derived groups, rates and total before posting. Older posting
operations are unchanged when VAT sync is off. No new object IDs are used.
Only Normal VAT and local currency are supported. Publish **1.12.0.0 or later**
for correct explicit-local-currency handling; 1.10.0.1/1.11 incorrectly cleared
that currency and could select the wrong VAT rounding policy. See
[VAT setup and activation](../../docs/BUSINESS_CENTRAL.md#item-vat-and-customer-specific-taxes-optional).

Version **1.11.0.0** adds local-currency amount/VAT/invoice rounding to the
VAT configuration export, including VAT identifiers and tax grouping fields.
POS matches BC's whole-shilling or cent rounding, including cumulative VAT
and line discounts. The VAT total guard also accounts for enabled invoice
rounding without weakening its one-cent comparison.
Grant the updated **BreMac POS API** permission set (Sales & Receivables Setup
read access), apply `2026_12_07_000004_add_bc_rounded_sale_line_amounts.php`,
and refresh VAT/item configuration before opening new sales. Old snapshots
without rounding metadata fail explicitly. No company-wide BC rounding
settings are changed, and no new AL object IDs are used.

Version **1.12.0.0** preserves the customer's explicit local Currency Code
instead of normalizing it to blank. `GetVatConfiguration` exports customer
document currencies (including bill-to overrides) and the local currency
card's rounding. POS uses General Ledger Setup only for blank-currency
documents; explicit KSH uses the KSH card, matching manual BC orders.
VAT sales still reject foreign currencies and non-1:1 currency factors.
Payments and cash-change refunds retain the invoice currency and validate
retry ledger-entry currency. Publish the complete package (both codeunits
50601/50603 and the updated permission set with Currency read access), refresh
VAT/item configuration, then reload the POS PHP service. No new migration
is needed after the 1.11 rounded-line migration.

Version **1.13.0.0** supports unapplied manual M-Pesa excess and historical retry plans. Apply
`2026_12_08_000001_add_bc_change_payment_settings.php` and publish the extension.
The current POS settings retain only the **M-Pesa change** switch; its refunds
use the existing **Cash Payment Method Code**, not a separate change code.
Cash always posts net of change. With the M-Pesa switch off, the full confirmed
manual receipt posts, the invoice amount is applied, and excess stays open on
the BC customer account for manual reconciliation. No cash is given or recorded
for that excess, and it does not become spendable POS advance credit.
Other non-cash modes cannot fund change regardless of legacy settings.
Previously saved payment plans keep their original accounting on retry.

POS change defaults are configured separately under **Business Settings → System → Default account mappings**. The method defaults to Cash. The account falls back from an explicit cashier selection to the configured change account, then the enabled location/method account, then Default Payment Account. These POS ledger defaults do not replace the BC Cash Payment Method Code or balancing bank/G/L configuration, and do not relax cash-only change rules. The mapping fields have hover/focus help tooltips. This configuration change requires no new AL package or database migration.
At finalization, manual M-Pesa-funded change requires the cashier to confirm
giving cash change, then an active location-authorized supervisor's password or
PIN. Switch-off excess also requires supervisor approval, without a cash-payout
confirmation. The threshold is the remaining payable balance in split payments.
Approval is single-use, expires after 15 minutes, and is revalidated against
the cashier, customer, receipts, full payment amounts and change disposition
under receipt locks. POS credit sales default to disabled; use **Business
Settings > POS > Disable credit sale button** to explicitly enable or disable
them. The server enforces this setting; Add Sale invoices are unaffected.
This POS-only change needs no new AL package or migration.
Test payment, refund and retry behavior in a BC test company before production.

Version **1.9.0.0** adds `ApplyPosPayment` for cash, card, cheque, bank transfer,
other and all seven custom POS payment modes. The existing automatic-posting
toggle is now **Automatically post and apply POS payments**; its saved state is
preserved. Publish this extension and apply
`2026_12_07_000002_add_bc_pos_payment_methods.php` before activating the POS update.
Configure a BC Payment Method Code and balancing account for every used mode,
including **Cash Payment Method Code**. Unmapped modes fail explicitly.
At POS checkout, cashiers enter the cash actually received, including in split
payments. The POS shows the change and requires the combined payments to cover
the sale before finalizing. Non-cash-only checkout is unchanged.
Advance remains BC-managed and never creates a second receipt of existing funds.
Change is allocated once against cash, then M-Pesa, then other tender lines.
The shared journal routine posts/applies the full tender and any cash refund
atomically, while the original M-Pesa SOAP operations remain compatible.
Retries reuse the posted invoice and stable payment identifiers and check
payment/refund methods as well as amounts. Validate the journal entries and
balances in a BC test company before enabling.
See [automatic payment setup](../../docs/BUSINESS_CENTRAL.md#automatic-pos-payments).

Version **1.7.0.0** adds `ApplyConfirmedMpesaPayment`. Publish this version before
activating the matching POS update. In **BC Payment Settings**, enter an existing
Payment Method Code with its balancing bank or G/L account configured. In
**section 1: Integration mode**, enable **Automatically post and apply POS payments**
(off by default; requires the
POS auto-post toggle migration). When off, invoices still sync and the saved
method is retained, but payment posting/application is skipped. Confirmed
POS M-Pesa receipts are posted and applied to their posted sales invoices only
when BC and this toggle are enabled; prompts, subscriptions and Add Sale credit invoices are not
payments. The integration user needs standard customer-payment posting rights
in addition to the updated extension permission set. Only local-currency
invoices are supported; unsupported overpayment and configuration failures are explicit
errors. Payment retries verify the receipt/customer/invoice/amount and retain
the posted invoice. See [the payment configuration guide](../../docs/BUSINESS_CENTRAL.md#confirmed-pos-m-pesa-payments).

Version **1.8.0.0** adds `ApplyConfirmedMpesaPaymentV2` for M-Pesa receipts with
cash change. Configure the **Cash Change Payment Method Code** with its cash
balancing account before using overpayments. The codeunit posts the full payment,
applies the net amount to the invoice, and posts/applies the cash refund in the
same SOAP operation. Duplicate or reversed entries require reconciliation;
they never cause replacement payments. Publish this version before the POS
update, and verify posting/account permissions in a test company.
For new direct customer receipts, register branch C2B callbacks in POS Business
Settings. See [receipt and cash-change setup](../../docs/BUSINESS_CENTRAL.md#direct-customer-m-pesa-receipts-and-cash-change).

Version 1.6.1.0 adds the selected `reportId` to PDF responses. Publish it before the matching POS update when report 50163 is configured: POS uses that ID to print only that report on an 80 mm roll, preserving its original scale and refusing to cut off content beyond the roll width. With two configured report IDs, an older extension does not identify which report was selected and POS reports that an extension update is needed. Receipt conversion requires `pdftoppm` and PHP's GD extension and renders at 300 DPI without changing the report's colors or contrast. Configure the printer for 80 mm paper, actual size, and no headers or footers. The selected paper length controls pagination; use a continuous-roll or suitably long paper setting to avoid splitting a receipt across pages. Print darkness also depends on the printer's density setting, thermal paper and print head.

When the Operations Hub toggle **Allocate BC item tracking before posting sales** is enabled, the sale payload carries `allocateItemTracking: true` and the codeunit allocates item tracking for every tracked sales line before posting: open positive item ledger entries at the sale location are consumed first-expiry-first (FEFO), then undated stock in entry order, writing surplus `Reservation Entry` records with the lot, serial, and package numbers of the consumed layers. Items without an Item Tracking Code are skipped, and when the toggle is off (or an older POS omits the property) posting behaves exactly as before. If tracked stock is insufficient, the codeunit raises a clear error and nothing posts.

Every print first calls `AuthorizePostedInvoiceReprint`, which runs the standard `Sales Inv.-Printed` registration and increments the invoice's `No. Printed` counter. POS then requests a freshly rendered report so copy-number fields contain the new value. To refuse reprints, raise an `Error` from a `Sales Inv.-Printed` subscriber or `OnBeforeAuthorizePostedInvoiceReprint`; POS shows the BC error and prints nothing. There is no cached-PDF, standard API `pdfDocument`, or POS-receipt fallback when the sales codeunit is configured.

## Self-healing behaviors

The integration repairs the common failure modes of restored or rebuilt BC environments on its own:

- **Stale company GUID.** Recreating or restoring a BC company keeps its name but changes its GUID. When BC reports the stored company ID as unknown, POS re-resolves the company by its stored name through `/companies`, persists the fresh GUID, and retries the request.
- **Lost OData web services.** Manually published web services disappear with a rebuilt tenant. Inventory reads fall back to the extension's auto-registered API route, and salespeople default to the `posSalespeople` API when no OData URL is configured.
- **Posted number series collisions.** Before posting, the codeunit checks the upcoming posted-invoice and posted-shipment numbers. When the next number of a series is already assigned to an existing record (the "Cannot post the sales invoice because its ID ... is already assigned" error), the series is advanced past every used number and posting continues with the next free one. Collision-free series are never touched.
- **Gap-filler documents.** A failed posting attempt can leave a BC draft order behind with posting numbers already assigned; deleting it on retry makes standard BC insert an empty "avoid gap in No. Series" posted invoice. The codeunit blanks the draft's external document number before deleting it and skips zero-amount documents when resolving the posted invoice, so POS always maps and prints the real posted sale.
- **Lost posting connections.** Posting uses a 120-second timeout, and if the connection still drops while BC is processing, POS checks whether the posted invoice exists before treating the sale as failed — a slow posting never cancels an actually posted sale. Concurrent postings from many tills are safe: tracking entry numbers are assigned under a table lock and sale posting reports live status to the cashier via `GET /sells/pos/bc-post-status`.

## Build and publish the extension

1. Open `BreMacPOS` in Visual Studio Code with the Microsoft AL Language extension.
2. Create or update `.vscode/launch.json` for the target Business Central server instance.
3. Download symbols.
4. Build the extension.
5. Publish and install the generated `.app` package.
6. Assign the `BreMac POS API` permission set to the integration account.

For guard regression checks, install the extension and the `BreMacPOS.Tests` app in a sandbox, then run codeunit 50610 with a BC test runner.
The experimental quantity-guard tests deliberately reject a mismatched base
quantity, a save-time quantity change and an unguarded pricing payload; an
additional test subscriber stops the posting tests if either check fails. They require a posted item
invoice with a valid item unit, location, branch, salesperson and allowed work
date. Compilation alone does not run these tests.

Version 1.16.0.0 permits different posting keys to share an external document number and exposes `ReleaseUnpostedSale` for administrator-verified unposted sales. The POS resolution workflow also requires its database migration and refreshed route/view caches. Only release after independently confirming that posting stopped and no invoice, shipment or payment exists; the BC operation cannot establish that an active posting session or payment is absent. Restrict the integration credentials, since callers with access to the codeunit can invoke the release operation directly. See [sale review guidance](../../docs/BUSINESS_CENTRAL.md) for the full workflow.

Version 1.17.0.0 adds a rollback-capable draft preparation codeunit. Confirmed below-unit-cost line-price errors return the affected item and permit price correction without a hold; uncertain failures remain protected. Publish the updated extension and assign its updated permission set. The price regression test needs an initialized sandbox with a posted item invoice, location, branch dimension, active salesperson and allowed work date; it injects a validation error without posting an invoice.

Version **1.18.0.0** returns all rolled-back preparation errors as
`sale_validation_failed` (retaining `price_below_cost` for recognized price
errors), with the original BC message and item number where available.
Tracking allocation and posting-number validation are included in preparation.
POS can correct or remove rejected lines and retry the same reference without
administrator release. Failures after the actual posting call starts remain
protected. The VAT configuration also exports each item's **Last Direct Cost**
for advisory net-price warnings in POS and Add Sale; run VAT synchronization
after publishing. Build and run the sandbox rollback tests before deployment.

The integration account also needs standard API permissions to:

- Read companies, locations, items, customers, vendors, purchase invoices, and posted sales invoices.
- Create, post, and delete sales orders through the published sales codeunit.

## API URLs

Standard API:

```text
https://SERVER:PORT/{instance}/api/v2.0
```

BreMac inventory API (recommended inventory URL):

```text
https://SERVER:PORT/{instance}/api/bremac/pos/v1.0/companies({company_id})/posInventoryEntries
```

Sales codeunit SOAP web service (publish codeunit `BreMac POS Sales Integration` as service name `BreMacPOSSalesIntegration`):

```text
https://SERVER:PORT/{instance}/WS/{company}/Codeunit/BreMacPOSSalesIntegration
```

Replace `{instance}` with the Business Central server instance name. Keep the literal `{company_id}` placeholder in the inventory URL; POS replaces it with the configured company GUID. Leave the Operations Hub salespeople URL empty so POS uses the extension's `posSalespeople` API.

## Authentication

Operations Hub supports:

- Basic authentication using a BC username and web service access key/password.
- OAuth 2.0 client credentials using a token URL, client ID, client secret, and scope.
- A pre-issued bearer token.

Credentials are encrypted in the POS database and are not returned in settings JSON responses. Leave the secret field blank when editing settings to preserve the existing secret.

## Scheduler

The scheduler must run every minute:

```cron
* * * * * cd /path/to/pos && php artisan schedule:run >> /dev/null 2>&1
```

In **System settings → Business Central sync**, enable automatic sync, set an interval in minutes (minimum 1), and choose the daily full-sync time in East Africa Time. Existing and new installations default to enabled, every minute, with a full reconciliation at 03:15 EAT. The interval is measured from the start of the previous scheduled delta run; a missed run starts on the next scheduler tick. Disabling the switch stops both scheduled runs, including automatic retries of eligible pending sales, but does not stop a run already in progress, manual synchronization, or normal sale posting. The BC integration must also be enabled. The switch does not install or start the server cron job above. A process-held file lock and a cache lock prevent overlapping manual and scheduled runs. The scheduler and web worker must be able to access the same lock file; multi-server installations must share both the lock filesystem and cache.

If another sync is still running when the daily full run attempts to start, it is skipped; run a manual full sync or wait for the next daily run.

Manual synchronization:

```bash
php artisan business-central:sync          # changes since the last successful sync
php artisan business-central:sync --full   # everything
```

The command exits successfully without contacting BC when the integration is disabled.

**Save and sync now** in Operations Hub saves the settings, starts the synchronization as a detached background process (falling back to an inline run when the host cannot spawn processes), and reports live progress through `GET /admin/settings/business-central/sync-status`. The background process appends its output to `storage/logs/business-central-sync.log`.

## Data mappings

| Business Central | POS |
|---|---|
| Item number | Product SKU and variation sub-SKU |
| Item display name | Product name |
| Base unit of measure | Product unit |
| Unit cost | Default purchase price |
| Unit price | Default selling price |
| Blocked item | Inactive product |
| Customer number | Contact custom field 1 and contact ID |
| Customer display name and details | POS customer |
| Vendor number and details | POS supplier and vendor mapping |
| Salesperson/purchaser ID and code | Imported salesperson available for POS user mapping |
| POS transaction creator | Mapped BC salesperson on the sales invoice |
| POS cashier's full name | "Your Reference" on the BC order and posted invoice |
| Location GUID/code | Configured POS branch/location mapping |
| Remaining Item Ledger Entry quantity | POS branch quantity available |
| POS invoice number | BC external document number |

On the Units page, administrators can configure separate default units for new Add Sale and POS lines (for example WHL and PCS). Each page default overrides the configured sale unit when available for the product; otherwise the existing product or business default is used. Cashiers can still change the unit.

## Location behavior

One configured BC company can contain multiple BC locations. Each enabled POS branch maps to exactly one BC location code.

Optional branch cashbooks are configured in **BC Payment Settings** using BC
Payment Method Codes whose balancing accounts belong to the branch. The
administrator selects global fallback or blocking for missing codes; existing
payment plans retain their codes. Older unsnapshotted payments require the
audited sale-review workflow. See `docs/BUSINESS_CENTRAL.md` for deployment,
worker-draining and reconciliation requirements.

During the first sync, POS resolves the BC location code through the standard `locations` API and stores its GUID. If the administrator changes the location code, the stored GUID is cleared and resolved again.

For standard API posting, every invoice line includes the resolved BC `locationId`. Codeunit posting sends the mapped location code; the selected operation determines how it is applied.

Inventory synchronization runs independently for every enabled mapping. Before applying the BC result, POS resets mapped-product quantities for that POS branch to zero, then applies the quantities returned for the mapped BC location. This ensures items that reach zero in BC do not retain stale POS stock.

## Sale idempotency and failures

- POS records a synchronization mapping before sending a finalized sale.
- The POS invoice number is sent as BC's external document number.
- Before posting, the codeunit checks posted invoices for the same external document number and customer, ignoring zero-amount gap-filler documents, and returns the existing invoice instead of posting twice.
- A stale draft order from an earlier failed attempt is deleted before a new one is created, with its external document number blanked so any gap-filler document BC creates can never be mistaken for the sale.
- Non-idempotent POST requests are not automatically retried.
- Unmapped POS branches fail explicitly instead of using the wrong BC location.
- Unmapped POS users fail explicitly instead of using the wrong BC salesperson.
- Failed sales remain recorded in POS and are retried by the scheduler when it is safe to do so (with strict mode, a BC error cancels the sale instead).

## Invoice settlement

Extension 1.5.1.0 adds read-only API page 50608 for invoice Customer Ledger Entries. It calculates Amount and Remaining Amount from detailed entries and exposes the Open flag. Reassign/update the `BreMac POS API` permission set as needed: it now includes read access to Customer Ledger Entry and Detailed Customer Ledger Entry.

With BC enabled, Add Sale creates an unpaid invoice without local payment lines; only POS handles counter payments. Every sync checks posted Add Sale invoice numbers and customers against the ledger API, including previously closed invoices so payment unapplication is detected. Due/Partial reflects the remaining balance; Paid requires both zero remaining and a closed entry. A missing ledger entry is recorded as unresolved in the synced sale mapping's `last_error`, logged, and shown in invoice settlement details. Other invoice balances continue; the overall run reports a warning and an unresolved count. The mapping remains synced so historical invoices are not accidentally queued for reposting. A later valid ledger match clears the warning. Existing verified snapshots are retained; invoices with no verified snapshot stay due. Inconsistent ledger data and API failures still fail explicitly. POS counter-sale payments and BC-disabled behavior are unchanged.

The snapshot columns on `transactions` store the BC invoice amount, remaining amount, Open flag, and last check time. These are not synthetic POS payment records or cash/bank postings. Old local payment history is retained but excluded from the BC-managed invoice balance shown in the sales list/details. Do not treat BC settlement as proof of a cash payment; applications can also include credits.

Publish extension 1.5.1.0+, apply `2026_12_03_000002_add_business_central_invoice_payment_snapshot.php`, and deploy/reload the POS PHP code before using this behavior. If the API or permission is missing, the invoice-balances synchronization stage reports the BC error rather than declaring invoices paid.

## Sale location and branch resolution

With **Route sales to the customer’s mapped BC branch** off (the default), existing `PostSaleV4` and POS behavior is unchanged. V4 prefers the customer's BC Location Code and retains the existing custom Branch Code handling.

To enable routing, first deploy the updated extension and POS migrations and configure the sales codeunit URL. Save the BC company, load its locations in Operations Hub, and map each enabled BC location to one active POS branch. Administrators may create branches using the existing branch form, subject to normal business, permission, and subscription restrictions. Grant cashiers access to every branch where their customers may be routed.

Customer sync imports BC Location Code through `posCustomerLocations`. Add Sale and POS select the customer's mapped active branch, or retain the cashier's selected branch if no active mapping exists. Changing the branch with items present requires confirmation and clears the items. Incompatible draft branch changes are rejected; payments still go to the current register. Stale or unauthorized branch submissions are rejected.

Routed transactions snapshot the BC location code and use `PostSaleV5`, including on retries after settings or mappings change. V5 uses that exact location, sets Global Dimension 1 from the BC customer or, if blank, the location's default dimension for General Ledger Setup's Global Dimension 1, and errors if neither value exists. The location API displays that default for setup. The Philmed eTIMS Branch Code is not used as the reporting dimension in V5. A missing updated codeunit causes an explicit error; there is no standard API or V4 fallback for routed sales.

## Deployment

Publish the updated BC extension first, deploy the PHP and JavaScript changes, and run migrations before enabling the routing toggle:

```bash
php artisan migrate --force
php artisan optimize:clear
php artisan view:cache
```

Reload the web server or PHP-FPM service actually serving the site when its OPcache has `opcache.validate_timestamps=0`; CLI commands can otherwise see fresh code while web requests use stale code. On the current `solutions.bremac.co.ke` Apache configuration, PHP is served by Apache's PHP 8.4 module, so a graceful Apache reload is needed. Deployments using PHP-FPM should reload their active FPM service instead.

Required migrations create:

- Business Central configuration columns on `admin_settings`
- `business_central_mappings`
- `business_central_location_mappings`
- `business_central_salespeople`
- The default-off branch routing setting and per-transaction BC location snapshot

## Troubleshooting

### New BC items do not appear in POS

- Confirm the integration is enabled.
- Run `php artisan business-central:sync` and inspect its output.
- Confirm the scheduler is running.
- Confirm the integration account can read the standard `items` API.
- Confirm the item has a number and is in the configured BC company.

### Inventory is wrong for a branch

- Confirm that the POS branch is enabled in the mapping table.
- Confirm the BC location code exactly matches BC.
- Confirm the inventory API URL uses the BreMac endpoint.
- Check that Item Ledger Entries use the expected BC location code.
- Use **Save and sync now** after correcting a mapping.

### A sale is not posted

- Confirm the sale is final and is not a subscription invoice.
- Confirm its POS branch has an enabled BC mapping.
- Confirm the customer has a BC customer number in POS contact custom field 1.
- Confirm the transaction creator is mapped to an active BC salesperson in Operations Hub.
- Confirm every sold item SKU exists as a BC item number.
- Check `storage/logs/laravel.log` and the Operations Hub last synchronization error.

### "You must assign a lot number for item ..."

The BC item enforces item tracking but the **Allocate BC item tracking before posting sales** toggle is off. Enable it in Operations Hub (requires extension 1.3.0.0+); the codeunit then allocates lots FEFO before posting. If the error persists with the toggle on, the location has no remaining lot-tracked stock for that item.

### "Cannot post the sales invoice because its ID ... is already assigned"

The posted number series points at a number that already exists (typical after a company restore). Extension 1.4.0.0+ advances the series automatically on the next attempt. On older extensions, open the BC number series and set **Last No. Used** beyond the highest existing posted document.

### "The specified company ID ... does not exist"

The BC company was recreated or restored and its GUID changed. POS re-resolves the company by name automatically on the next synchronization. If the company was also renamed, reload companies and reselect it in Operations Hub.

### The printed BC invoice is empty or zero

POS resolved a gap-filler document ("Document created to avoid gap in No. Series") left behind by a deleted draft. Extension 1.4.1.0+ prevents this; the real posted invoice carries the sale amount and is matched automatically.

### Save and sync now shows no progress

Check `storage/logs/business-central-sync.log` for the background process output and confirm the scheduler cron entry targets this installation's `artisan` path.
