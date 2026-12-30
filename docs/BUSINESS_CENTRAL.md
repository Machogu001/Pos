# Microsoft Dynamics 365 Business Central integration

## Overview

BreMac POS can connect to Dynamics 365 Business Central without changing normal POS behavior when the integration is disabled.

When enabled:

- BC owns products, customers, vendors, salespeople, prices, blocked status, and inventory.
- POS synchronizes BC master data and stock continuously.
- POS sends finalized sales to BC and posts them as sales invoices.
- POS branches map to BC locations, ensuring sales reduce stock from the correct warehouse.

The current integration supports one BC company with multiple mapped BC locations.
The BC price snapshot and checkout flow remain behind default-off settings.
In **Business Central > Choose the integration mode**, enable **Sync BC sales
prices and promotions**, save, and run BC Sync. Then **Apply BC prices at
checkout** can be enabled after verifying the prerequisites and sales workflows.
When enabled, web POS automatically refreshes the quote after sale changes.
The cashier reviews the updated total and payment, and the server revalidates
the quote before saving. Mobile checkout does not yet apply these quotes, so keep the shared
checkout gate off until both clients are ready and tested.
For legacy BC Sales Price rules, customer-specific entries compete with other
applicable entries, including the bill-to customer's price group. Dates,
quantity, unit of measure, currency and other BC conditions also affect the
selected price; a customer-specific entry is not necessarily the winning price.
The BC extension reads dated bonus rules and applies their item, selected unit,
quantity bracket and effective dates to the guarded checkout quote. A zero bonus
upper limit means there is no upper quantity cap; blank start/end dates mean
there is no date boundary. Refresh the POS price snapshot after publishing
promotion changes. The pricing checkout remains default-off, so normal POS
sales do not apply BC bonus quantities until the quote is refreshed and the
checkout gate is enabled.
For the planned gift integration, an empty synchronized gift setup must leave
selling unchanged. If a gift setup exists but BC cannot confirm current
eligibility, the sale may continue without a gift and must warn the cashier.

## Enabling the integration

1. Sign in as superadmin.
2. Open **Operations Hub**.
3. Select the standalone **Dynamics 365 Business Central** card.
4. Enable **Business Central as inventory system of record**.
5. Select the POS business.
6. Enter the standard BC API URL and authentication details in **Connection**.
   In **BC services**, click **Load companies** and select the company by name.
   You can load companies before saving a new setup; entered credentials are
   used, or the saved secret if the secret field is blank. A single returned
   company is selected automatically. An enabled integration cannot be saved
   until a company is selected.
7. Enter the BreMac inventory API URL.
8. Configure authentication.
9. Enable each POS branch that should synchronize and enter its exact BC location code.
10. Select **Save and sync now** to import BC master data.
11. Reopen the card and map every POS user who makes sales to an active BC salesperson.
12. Save the settings again.

If the integration is disabled, the scheduler and sale listener skip BC processing and POS continues to work independently.

### Permission-controlled manual sync

Grant **Sync Business Central and view progress** under **Roles > Business
Central**. The permission can only be newly granted while BC integration is
enabled for that role's business. Existing grants remain saved but inactive
when integration is disabled. Apply
`2026_12_09_000001_add_business_central_sync_permission.php` first; it does not
automatically grant access to any role.

Permitted users see **BC Sync** in the normal and POS headers. It starts the
existing background synchronization without opening integration settings or
saving configuration. The separate progress window shows the current step,
percentage, record counts, completion, warnings and errors. Closing it does not
stop the job; click **BC Sync** again to view an active run. Both start and
progress requests enforce permission, enabled integration and the user's own
business. Users do not gain access to the integration modal or its settings.
Concurrent requests reuse an active run, and the existing command lock prevents
duplicate synchronization. Failed startup and unavailable progress report
explicit errors instead of leaving the window spinning indefinitely.

BC failures display only the original BC message with a **Business Central** label,
including SOAP faults, API errors and failed codeunit JSON results. Messages are
not shortened or stripped of field names such as `<Item No.>`. The persistent
error popup displays them as plain text, preserves line breaks and scrolls long
details. Posting-operation prefixes remain in the logs, not in the displayed
BC message. A separate popup footer states whether POS saved the sale or rolled
it back. Strict mode still rolls back POS; default mode still saves POS and
warns that BC will retry. Connection and protocol diagnostics remain visible
even when BC did not return a business-error message.

## Branch mapping example

| POS branch | BC location code | Result |
|---|---|---|
| Main | MAIN | Main sales and inventory use BC MAIN |
| XYZ Branch | XYZ | XYZ sales and inventory use BC XYZ |

The first synchronization resolves each location code to its BC location GUID. Standard API invoice lines use that GUID. With the sales codeunit, location selection depends on the routing mode described below.

Do not enable a POS location until its BC location code is correct.

### Customer branch routing (optional)

After deploying the updated extension and POS migrations, enable **Route sales to the customer’s mapped BC branch** in Operations Hub. It is off by default. Configure and save the BC company first, then load BC locations and map each enabled location to one active POS branch. The locations list also links to the existing branch creation form; the signed-in business, branch permissions, and subscription limits still apply.

On Add Sale and POS, a customer's synchronized BC Location Code selects its mapped POS branch. If it has no enabled active mapping, the selected POS branch is used instead. The cashier must have access to the resulting branch. Changing branches after adding items requires confirmation and removes those items; drafts with incompatible branch changes must be recreated. Payments remain in the cashier's current register.

POS and Add Sale invoice numbers are generated automatically, including when BC is disabled; manually submitted invoice numbers are ignored. Sales-order references are unchanged. Use sequential invoice schemes with distinct prefixes for sales sent to the same BC company, and ensure their counters are ahead of existing and unresolved numbers, including imported or historical BC documents. Concurrent allocations from the same scheme are serialized. A guarded final sale reserves its number before the sale transaction, so failed or uncertain sales can leave gaps; never reuse those numbers without reconciliation. Existing saved invoices keep their numbers when edited.

For an unsaved held, single-item cash sale, the original cashier (who must also be an administrator) can use **Business Central sale review → recover this cash sale with a new reference**. First independently verify that BC posting has stopped, this sale has no invoice, shipment or payment, it has not been re-entered, and cash was actually collected. Re-enter and check the original customer, branch, item, prices and cash amount; do not collect the cash again. Recovery requires strict BC posting, the original base unit and an unchanged matching sale. It retains the old BC guard and uses one deterministic replacement reference, so retries cannot create another replacement. Once the new sale is saved and BC sync is confirmed, the original POS guard is marked reconciled and linked to the new sale in the audit. An uncertain replacement remains held for investigation; do not retry it as a different sale. Other sale types and incomplete or changed details require manual reconciliation.

Invalid duplicate BC location mappings are shown as a Business Central setup error instead of opening a sale at an ambiguous branch. BC posting errors, including missing customer or location branch dimensions, are shown to the cashier: strict mode rolls back the POS sale, while retry mode keeps it and reports the failed sync. If Add Sale's Post & Print cannot sync, it shows the warning without printing; the saved sale remains available for retry.

On the user edit page, selecting individual locations clears **All Locations** and overrides location access inherited from a shared role. Admin-role users retain access to all locations. If an open register is at a location the user can no longer access, close it before opening a register at an assigned location.

BC posts using the selected location and the customer's Global Dimension 1. If the customer has no Global Dimension 1 value, BC uses that location's default value for the General Ledger Setup Global Dimension 1; posting fails if neither exists. Queued routed sales retain their original location even if the mapping or toggle changes. They require the updated BC sales codeunit and never fall back to the standard invoice API.

### Suspended POS sales and supervisor approval

On a customer card, **Business-wide default POS customer** provides a fallback for all locations, while **Default POS customer for locations** overrides it for the selected branches. Removing a branch assignment restores the business-wide default. Changing the POS location manually loads its default; when BC customer routing changes the branch, the selected customer is retained. These settings do not change BC customer mappings or the Add Sale default. Refresh open POS screens after changing them.

Suspended POS sales remain in POS and are not posted or retried in BC until completed. Their stock remains reserved in POS, including after a BC inventory refresh. Cashiers can reopen their own suspended sales; administrators and users with **Approve POS line removal and cancellation** can access other suspended sales at their permitted locations.

Unfinished POS items are saved in the current tab's browser session and restored after a refresh, including the original sale reference. This is not a saved draft: closing the tab, clearing browser data, or switching devices can lose it. In-app navigation shows a recovery-aware confirmation; refresh and tab closure retain the browser's own warning, whose wording is controlled by the browser. Check restored quantities and prices; payment details and attachments are not saved and must be entered again. Check M-Pesa receipts before prompting again. If a submission was interrupted, the cashier must check the sales list and confirm the outcome before resuming or clearing the browser copy. If the saved sale, customer, or branch can no longer be verified, checkout is blocked until the browser copy is reviewed or discarded.

After successful checkout, the restored-sale notice is cleared. A cashier cannot
edit or delete a sale synchronized to BC, even with ordinary sale change
permissions; ask an administrator to reconcile it. Administrator actions remain
subject to the existing permissions and safeguards.

Supervisor approval is disabled by default. Enable it under **Business Settings > Supervisor settings** to require approval for POS quantity reductions, line removal, cancellation, and deleting a suspended sale. Quantity reductions include changes through the line subtotal or unit selector, and the approval prompt shows the old and new quantities in base units. Designate supervisors on the user edit page or grant the **Approve POS line removal and cancellation** role permission; turning off the user switch does not remove a role permission. Supervisors need an active login and access to the sale location. An administrator with user password reset permission can set a separate six-digit supervisor PIN on the user edit page. At approval, enter either the supervisor's login password or PIN without a username; duplicate matching credentials must be changed before they can be used. Approval attempts are rate-limited. Saved line quantity reductions and removals, and suspended-sale deletions, are verified server-side; unsaved line changes and cancellation of an unsaved sale exist only in the browser and cannot be enforced against a deliberately modified browser. Fingerprint approval is not available until a compatible scanner and integration are identified.

If a suspended sale was already posted to BC before this change, POS blocks editing and deletion and asks an administrator to reconcile it; this update does not reverse posted BC invoices.

### BC receipt report 50163

Install BreMac POS BC extension 1.6.1.0 or newer before deploying the matching POS update. When BC selects report 50163, POS prints its original layout at 80 mm wide and trims unused space after the last content; other reports keep their existing layout. Content outside the 80 mm width causes an error rather than being cut off. With separate registered and unregistered report IDs, an older extension cannot identify which was selected, so printing reports an update requirement.

Select the 80 mm roll in the browser/printer settings and use actual size (100%); disable headers and footers. The printer's selected paper length determines pagination: a short fixed-length setting can split a receipt across pages, while a continuous-roll or suitably long paper setting avoids unnecessary cuts. Driver margins and hardware limits can still affect the physical result.

## Product synchronization

New BC items normally appear in POS within one minute.

| BC item value | POS product value |
|---|---|
| Number | SKU |
| Display name | Name |
| Base unit of measure | Unit |
| Unit cost | Purchase price |
| Unit price | Selling price |
| Blocked | Inactive |

BC items are created as single-variation POS products. Existing single products with the same SKU are updated. Variable products are not overwritten when their product SKU collides with a BC item number.

BC is authoritative. Later changes to the name, unit, cost, selling price, or blocked status overwrite the synchronized POS value.

When a VAT posting combination is missing, the error identifies the item and
its VAT product group, plus either the customer and VAT business group or the
POS catalog VAT business-group setting. `(blank)` means an explicitly blank
BC group, not a missing item. Check the item/customer groups and the exact
combination in BC VAT Posting Setup, then synchronize VAT; do not assume a
blank group needs a new setup without confirming the intended tax treatment.

### Item VAT and customer-specific taxes (optional)

Publish BreMac POS extension **1.12.0.0+**, update the integration user's
**BreMac POS API** permission set (read access to **VAT Posting Setup**,
**Currency**, and **Sales & Receivables Setup**), and apply migrations
`2026_12_07_000003_add_bc_vat_sync.php` and
`2026_12_07_000004_add_bc_rounded_sale_line_amounts.php`. In integration mode,
enable **Sync BC VAT and item taxes**, set the catalog VAT business group
(`LOCAL` by default), save and synchronize. The sales SOAP codeunit must be
configured. The switch starts **off** on new and existing installations;
when off, the existing synchronization and sale flows are unchanged.

The extension's `GetVatConfiguration` reads the real **VAT Posting Setup**
table, each item's **VAT Prod. Posting Group**, and each customer's
**VAT Bus. Posting Group**. POS creates/updates Tax records named exactly
after the VAT product group, retaining a distinct internal tax ID for each
business/product group pair. The same displayed code may therefore have
different percentages for LOCAL and FOREIGN. Do not edit imported taxes
manually. Missing combinations never silently become zero-rated.
The customer and item VAT group codes do not need to match: for example,
customer LOCAL and item VAT16 select the LOCAL/VAT16 posting setup.
**Gen. Bus. Posting Group** is not the customer's VAT business group;
a blank VAT business group uses the explicit blank-group posting setup.

Customer VAT and currency lookup uses the synchronized BC customer mapping,
falling back to the contact's legacy BC number only when no mapped number
is available. Customer synchronization refreshes that legacy number after
a BC customer renumbering. Missing-customer, unmapped-customer and missing
VAT-import errors identify the affected customer and number separately.

BC **Unit Price is treated as net**, as agreed for this integration:

| BC net unit price | Applicable VAT | POS VAT-inclusive unit price | Unit price sent to BC |
|---|---|---|---|
| 100 | 16% | 116 | 100 |
| 100 | 8% | 108 | 100 |
| 100 | 0% | 100 | 100 |

The examples above assume normal cent rounding. POS imports both General
Ledger Setup rounding and the explicit local-currency card's rounding.
It preserves the selected customer's document Currency Code, including a
bill-to customer's currency override, rather than clearing it to blank.
Blank-currency documents use General Ledger Setup; explicit KSH documents
use the KSH currency card, even when KSH is also the company's LCY Code.
These settings can differ. No company-wide BC setup is changed.
Line amounts and discounts
are rounded first, and VAT is rounded cumulatively for matching BC VAT
identifiers/tax groups, just as on BC sales lines. With amount precision **1**
and VAT rounding **Down**, net unit price **5.382** at 16% totals **5** for one
unit (rounded net 5, VAT 0), but **62** for ten units (net 54, VAT 8).
If the explicit KSH currency card uses precision **1** and VAT rounding
**Nearest**, the same one-unit sale instead totals **6** (net 5, VAT 1).
The active document currency determines which policy applies; never force
General Ledger Setup's Down rule onto an explicit-currency document.
The Tax code/rate remains VAT16/16% even when the rounded VAT amount is zero.
Prices Including Tax are calculated, not independently editable.

Product catalog prices use LOCAL (or the configured catalog group) and
blank-currency LCY rounding. POS and
Add Sale lines instead resolve the selected customer's group from the imported
configuration and its actual document-currency rounding, so a FOREIGN customer's
rate can differ from LOCAL. Select a
BC-mapped customer before adding items. Tax and inclusive price remain visible
even if the business's inline-tax display is off. Remove existing items before
switching customers so their tax cannot remain tied to the previous customer;
normal supervisor removal approvals still apply. Stale drafts or suspended
lines may require removing/re-adding items after a VAT change.
BC VAT sale forms retain at least four decimals for unit prices, per-unit VAT
and line discounts, and at least two decimals for totals/payments, even when
the business's display precision is zero. This also applies when switching
between base and alternate units, preventing rounded inputs from changing
the net price or failing VAT validation. Non-BC-VAT forms keep their existing precision.
Exact rounded line net/VAT/discount/gross amounts are stored separately so
repeating per-unit decimals do not alter receipt totals or later retries.
POS applies BC invoice rounding to the final amount and payment amount;
other POS rounding methods are ignored for BC VAT sales.

POS validates the submitted Tax ID, discounted net price, VAT and inclusive
price. Invoice-level additional tax is rejected to avoid double taxation.
`PostSaleV6` sends **net** unit prices, quantity, unit, discounts, expected
VAT group/rate and the expected gross invoice total; it does not send an extra
VAT amount for BC to add. BC forces **Prices Including VAT = No**, derives VAT
from its own posting setup, and refuses posting if groups, percentages or the
gross document total differ by more than one cent. Unsupported charges or
discount arrangements must be reconciled, not silently posted with a different
total. Only **Normal VAT** and local-currency invoices are supported; reverse
charge, full VAT and sales-tax calculations report an explicit error.
Additional invoice discounts, rewards and charges are rejected; use supported
item-line discounts. Nonzero BC VAT-base discounts are also rejected explicitly.
Extension **1.12.0.0** corrects 1.10/1.11's currency normalization: explicit
local-currency codes are preserved, not converted to blank. The header must
match the imported customer document currency and have a 1:1 currency factor.
Other nonblank currencies and non-1:1 factors remain rejected. POS payments
and cash-change refunds use the posted invoice's currency, and retries verify
that existing ledger entries use that same currency. This avoids applying
the wrong VAT rounding policy or introducing unintended currency conversion.

While VAT sync is on, every item sync refreshes the full VAT configuration
and item list: VAT Posting Setup changes do not update item timestamps.
This intentionally trades delta-only performance for correct rates and gross
catalog prices. Missing/outdated extensions fail explicitly. The saved
configuration is scoped to the BC company and POS business; changing either
requires synchronization before sales can use VAT.
After upgrading to 1.12, refresh VAT/item configuration before selling:
an old snapshot without customer/currency rounding metadata is rejected rather
than assuming LCY defaults. Publish the entire extension, including helper
codeunit 50601, sales codeunit 50603, and the permission set.
No additional migration beyond the two VAT migrations above is needed.
Refresh configuration/items only during rollout; a full sync
also retries pending financial transactions.

Automated tests mock BC financial calls. Verify 16%, 8%, zero-rated, LOCAL and
FOREIGN examples and the posted invoice/payment amounts in a BC test company
before enabling in production. No live financial postings are sent by tests.

### Item barcodes (optional)

Run the POS migrations and install the updated BreMac POS BC extension first. The BC company must also have ALProject3's Item field 50190, **Bar Code No**, of type `Code[100]`. Then enable **Sync BC item barcodes** in Operations Hub and run a synchronization. It is off by default; without it, existing integrations and standalone POS behavior are unchanged.

The barcode is stored separately from the SKU, including leading zeroes; BC item numbers remain the SKU and the identifier used to post sales. Each sync reads all BC barcode values, including changes and cleared values, even when there are no changed standard item records. Missing BC API/field, malformed data, or duplicate BC barcodes fail the sync and leave existing barcodes unchanged. Check the sync status and resolve the BC setup or data before retrying.

On Add Sale and POS, type the barcode to find it in product suggestions, or scan into either item search field with a scanner configured to send Enter. Barcode suggestions are included when SKU searching is enabled. An exact barcode scan adds the item using the selected permitted branch and the normal stock checks; scanning it again increments the existing line when it does not require serial numbers or modifiers. The search field remains ready for the next scan. Conflicts with another product's barcode or SKU are reported instead of choosing a product. Ordinary searches and SKU entry continue to work. Disabling the toggle stops barcode lookup and synchronization but retains stored values; re-enable and synchronize before scanning again.

#### Weighing-scale labels

Enable **Weighing Scale** in POS settings and select **EAN-13** for scale products. In **Weighing Scale barcode Setting**, **Quantity digit length (total)** includes the fractional digits; **Quantity decimal places (weight units)** places the decimal within that field, not after additional digits. For prefix `21`, SKU length `5`, quantity length `5` and decimal places `3`:

- `2110011000253` resolves item `10011` with **25** pieces when its base unit disallows decimals.
- `2110010002104` resolves item `10010` with **0.210 KG** when its base unit allows decimals.
- `2110010008502` resolves the same weight item with **0.850 KG**.

The optional product SKU prefix (for example `ITM`) is prepended only for product lookup and does not occupy barcode digits. The final printed digit is always a GS1 modulo-10 checksum. Standard EAN-13 labels remain 13 digits; custom-length numeric scale labels use the configured prefix length + SKU length + total quantity length + one checksum digit. Both scanning and pasting followed by Enter use the same decoding and base-unit quantity.

Repeated scale labels for the same variation add their decoded quantity or weight to the existing base-unit line, regardless of the normal item-addition setting. For example, 25 + 40 pieces becomes 65, and 0.210 + 0.850 KG becomes 1.060 KG. Each label is still server-validated before changing the line; totals and stock validation refresh after accumulation. Different sale units or selected lots, serial-number items and items with modifiers keep separate lines rather than mixing incompatible quantities or details.

Existing saved split integer/fraction layouts retain their behavior until settings are saved. The settings form converts their quantity width to total digits when saving the new layout. Set pieces units to disallow decimals and weight units to allow decimals; names such as `PC` or `KG` alone do not control this. Users with an existing session should sign in again after another administrator changes the scale layout so their scanner configuration is refreshed.

## Customer synchronization

All BC customers synchronize to POS customers. The BC customer number is stored in POS contact custom field 1 and in the integration mapping used when a POS sale is sent to BC.

Customer details synchronized include:

- Customer number and display name
- Tax registration number
- Address
- City, state, country, and postal code
- Phone and email
- Blocked/active status

## Vendor synchronization

All BC vendors synchronize one way from BC to POS suppliers. Vendor number, display name, tax number, address, phone, email, and blocked status are updated on each synchronization. POS does not create or update vendors in BC.

Customer and vendor mappings are stored separately, so a BC customer number and BC vendor number can be tracked independently.

## Salesperson mapping

The standard BC `salespeoplePurchasers` API supplies the salesperson list. Synchronization does not create POS login accounts and does not create salespeople in BC.

In Operations Hub, map each active POS user to one active BC salesperson code. A BC salesperson can be assigned to only one POS user. The mapping is stored by BC record ID and code rather than relying on a potentially duplicated display name.

If a POS user is not mapped, or the selected salesperson is blocked or no longer available in BC:

- The sale remains finalized in POS.
- BC synchronization fails with an explicit mapping error.
- No fallback or incorrect salesperson is used.
- After correcting the mapping, **Save and sync now** or the scheduler retries the sale.

## Inventory synchronization

Inventory is calculated separately for every enabled branch mapping.

The BreMac AL API returns open Item Ledger Entries for the requested BC location. POS sums remaining quantities by item and writes the result to the corresponding POS location.

Items that no longer have an open quantity in BC are reset to zero in the mapped POS branch, preventing stale stock.

## Sale posting

Only finalized `sell` transactions are synchronized. Subscription invoices are excluded.

When **Capture customer KRA PIN per invoice** is enabled, POS and Add Sale accept
an optional 11-character PIN for the current sale. POS stores it on that sale
record; BreMacPOS extension **1.19.12.0+** writes it directly to the sales
document's **VAT Registration No.** and does not validate the field that can
update the customer card. The posted invoice retains the entered value; it is
not intended to become the customer's saved PIN. Publish the required extension
before enabling this setting.

### Add Sale invoices versus POS counter sales

With BC enabled, **Add Sale** posts an invoice on credit; Post and Post & Print do not collect a payment or mark it paid. Only **POS** records over-the-counter payments in the current register. Add Sale payment fields are unavailable, and local invoice/customer-payment entry cannot settle these invoices. With BC disabled, normal POS payment behavior is unchanged.

The scheduler checks each synchronized Add Sale invoice against the BC **Customer Ledger Entries**, matching the posted BC invoice number and customer. In BC integration settings, enable **Sync POS credit-sale balances from BC** to also check synchronized POS sales with a due or partial balance. The toggle defaults to off. Turning it off stops adding POS sales but previously checked POS sales continue to sync; Add Sale behavior is unchanged:

- The full original amount remains: **Due**.
- The remaining amount has reduced: **Partially paid**, with the BC remaining balance displayed.
- Remaining Amount is zero **and** Open is false: **Paid**.

Once a POS sale has a valid BC balance snapshot, BC is authoritative for that invoice; further settlement must be recorded in BC, not in POS. The POS invoice and its existing local payment records cannot be edited in POS while BC is enabled. Those records are retained, but do not determine the balance, even if they were not posted to BC. Fully paid POS counter sales that were never checked are unaffected. Previously checked invoices continue to be checked after they are paid, so an unapplied payment can reopen them in POS. Until a valid ledger response arrives, a new Add Sale remains due and a POS sale retains its existing status; missing ledger entries, permissions, or API failures never count as proof of payment. A missing historical invoice is recorded as **unresolved** and does not stop checks for other invoices. The run completes with a warning and an unresolved count; invoice details show the reason. Existing verified snapshots are retained, and invoices are never automatically reposted. A later successful check clears the warning. Invalid ledger data or API failures still report an explicit failure. Balance panels show the last successful check. These balances reflect BC settlement/application, which may include credits, not necessarily a cash receipt.

When upgrading an installation that used `BUSINESS_CENTRAL_POS_BALANCE_SYNC`, the migration copies its current value to the toggle. After the migration, the environment variable is no longer needed.

Dashboard **Invoice due** uses the synchronized BC remaining amount for managed Add Sale and POS invoices. An Add Sale with no verified BC balance remains fully due on the dashboard; standalone sales continue to use local payments.

The **Sales Payment Due** list includes only finalized, non-suspended sales. Drafts and quotations are not invoice debts and do not appear in this list.

This requires extension **1.5.1.0+**, the `posCustomerInvoiceLedgers` API, its ledger read permissions, and the invoice-payment snapshot migration. Settlements update only payment status and balance snapshots: no POS cash-register receipt, local payment line, or bank-account posting is invented. Existing local payment history is retained and is not authoritative for BC invoice settlement.

### Optional POS checkout fields

Under **User Management → Roles → POS Sale**, **Show optional POS checkout fields (accounts and notes)** controls the visibility of the change-return method/account, payment account and its help text, sell note, staff note, and payment note. This permission is not granted automatically, including to Admin roles. It affects POS checkout and dynamically added payment rows only; Add Sale, purchase and expense forms are unchanged.

Hidden controls remain in the form so location/payment-method account mappings, cash and M-Pesa change processing, and existing notes/account selections are preserved. Amount, payment method, required payment-specific details, balance and change totals remain available. This permission controls screen visibility, not financial posting or integration settings.

Configure the defaults under **Business Settings → System → Default account mappings (by transaction type)**. **Default change return payment method** uses Cash when unset. For **Default change return payment account**, an explicit cashier selection is preserved; otherwise the configured change account wins, followed by the enabled location account for the change method, then **Default Payment Account**. Leaving the setting on **Automatic** uses that fallback without creating a separate change ledger account. Defaults are applied server-side for new POS sales, sale edits and payment-only updates, even when the optional controls are hidden.

The settings and visible checkout controls include keyboard-focusable help icons. Cash overpayments and M-Pesa cash refunds remain cash-only; changing the default method does not bypass those policies or enable change for other non-cash modes. Closed, deleted or other-business accounts cannot be configured as change defaults. These are POS ledger mappings only: continue to configure BC Payment Method Codes and balancing accounts in Operations Hub.

After deploying the permission migration, run `sudo -A -u www-data php artisan permission:cache-reset` (use the web-service account on other hosts). An ordinary CLI user may be unable to clear the web-owned file cache even when the permission was created successfully.

### Automatic POS payments

Publish extension **1.9.0.0+** and apply migration
`2026_12_07_000002_add_bc_pos_payment_methods.php` before activating this update.
In **BC Payment Settings**, configure **Cash Payment Method Code** and codes
for card, cheque, bank transfer, other and each custom payment mode used by the
business. Custom labels come from the selected BC business's payment labels.
Each BC method must have the correct balancing bank or G/L account and posting
permissions. An unmapped used mode fails explicitly before a new invoice posts;
unused modes may remain blank.

**Show Other and custom payment codes** is off by default. Turn it on to show
those fields in both global and branch settings. Hiding them does not delete
their saved codes or disable payment posting.

#### Branch cashbooks

After applying `2026_12_14_000003_add_bc_branch_payment_settings.php`, map
each POS branch to a BC location, then open **BC Payment Settings** and expand
the branch to enter its BC Payment Method Codes. In BC, each method must
already balance to the correct branch bank or G/L account. Turn on **Use branch
payment codes** and choose whether each missing code uses the global code or
stops posting. M-Pesa cash change uses the same branch's cash code. The feature
is off by default; no AL extension change is required.

Before deploying, drain in-flight sale submissions and synchronization jobs and
restart all PHP and queue/scheduler workers onto the new code before enabling
the feature. Do not mix old and new workers during activation. Use the normal
approved deployment procedure for the migration and any web-server reload.

Existing saved payment plans retain their original codes. When enabled, older
unfinished sales with payments but no saved plan require an administrator's
review; an older completed sale also requires review if it is later retried
without a plan. The review remains required if branch codes are turned off.
In **Business Central sale review**, independently check the BC invoice, every
payment and any refund, enter the original codes, explain the checks and approve
the plan. Approval is audited and eligible waiting or failed sales with a
recorded BC invoice may then retry automatically. Sales without a confirmed
BC invoice remain held for reconciliation. Approval does not verify BC or release a held sale: the existing
sale-guard reconciliation rules still apply. If the POS payments change during
review, reload and review them again.

The existing toggle is now labelled **Automatically post and apply POS payments**.
Its saved on/off state and existing M-Pesa/Cash Change codes are preserved.
When enabled alongside BC, persisted counter-sale payment lines post and apply
using their configured codes. M-Pesa still uses confirmed, consumed receipts
only, never the prompt or an unconfirmed tender amount.
**Advance remains BC-managed**: it spends existing funds, so POS does not create
a second receipt. Apply the existing customer credit in BC. Add Sale credit
invoices and subscription payments remain excluded.

Ordinary tender document numbers are `POS-{business ID in base 36}-{payment ID
in base 36}` (uppercase, no truncation); M-Pesa keeps its Safaricom receipt number.
Retries reuse these identifiers and verify the customer, invoice, amount and
payment method. Multiple POS databases sharing a BC company must not reuse these
ID combinations. Changing posted tenders, codes or allocations requires manual
BC reconciliation, not automatic replacement accounting entries.

Publish extension **1.13.0.0** and apply
`2026_12_08_000001_add_bc_change_payment_settings.php`. **BC Payment Settings**
now retains only the **Post M-Pesa change in BC** switch.
In **BC Payment Settings**, focus, hover over or tap the help icons
beside the title, M-Pesa switch and payment posting rules for setup requirements
and ON/OFF behavior. Cash always posts net
of change, regardless of old cash-change settings. With the M-Pesa switch on,
BC posts the full confirmed receipt and a separate refund using the existing
**Cash Payment Method Code** and its balancing cash account. There is no separate
change code. With the switch off, the full manual M-Pesa receipt posts, only the
invoice amount is applied, and excess stays open on the BC customer account for
manual reconciliation. POS does not record or give cash change for that excess,
or make it available as POS advance credit. Publish an extension supporting
unapplied payments; an unsupported codeunit fails before invoice posting.
Other non-cash modes cannot fund change, even if an old change setting is enabled.
Change is allocated once against cash first, then confirmed M-Pesa.
Legacy per-mode codes are ignored for new payment plans; the original migration
may have enabled M-Pesa from a shared change code, so review its switch before use.
The payment plan is retained after posting starts so retries do not silently
change accounting when settings change. Changed POS payment lines require
manual reconciliation. Negative tenders, noncash returns, excess cash change
and unsupported overpayments are rejected.

POS credit sales are **disabled by default**, including when an older settings
record has no credit-sale setting. Under **Business Settings > POS**, uncheck
**Disable credit sale button** to enable them, or check it to disable them.
Explicit saved choices are retained. The server rejects forged credit-sale
requests and underpaid POS finalization while disabled, including payment-only
edits. Ordinary paid POS checkout, drafts/suspended sales and Add Sale invoices
are unaffected.

Turning the toggle off preserves normal invoice synchronization and local POS
payments without payment-mapping checks. It does not reverse prior BC entries.
Do not enable until the extension, codes and balancing accounts are ready.
Validate cash-only, mixed tenders, refunds and retries in a BC test company.
Automated tests mock BC; they do not send real financial postings.

### Confirmed POS M-Pesa payments

In Operations Hub's BC integration settings, open **BC Payment Settings** and
enter the existing BC **M-Pesa Payment Method Code**. Its balancing account must
be a configured bank or G/L account. In **section 1: Integration mode**, enable
**Automatically post and apply POS payments**, directly below the required BC
posting switch, then save the integration settings. The **BC Payment Settings**
button beside the toggle opens the payment-method configuration. Closing or saving
that dialog returns to the BC setup without losing unsaved selections. This separate toggle
defaults to **off**, including existing installations. Publish
extension **1.9.0.0+** for the current all-tender flow, and apply migration
`2026_12_06_000005_add_bc_mpesa_payment_method.php`. The BC integration user also
needs normal customer-payment posting permissions and access to the balancing
account; the extension does not grant unrestricted accounting access.

Apply migration `2026_12_06_000006_add_bc_mpesa_auto_post_enabled.php` for the toggle.
Turning it off retains the Payment Method Code and normal BC invoice sync, but
skips automatic payment posting/application and its configuration checks.
It does not reverse payments already posted in BC.

With both BC and automatic POS payment posting enabled, a completed counter sale posts its invoice first, then posts
and applies each confirmed, sale-linked M-Pesa receipt to that invoice. Sending
an STK prompt alone never posts a payment. Subscription payments, unconfirmed
payments and Add Sale's BC-managed credit invoices are excluded. Disabled BC
keeps the existing POS payment flow.

At POS checkout, finalizing an M-Pesa line without a selected direct receipt or
confirmed STK payment can initiate its STK prompt. Wait for the result rather
than sending repeated prompts. A successful status query without callback receipt
metadata remains pending and cannot confirm the sale payment. If the outcome is
unclear, check the payment and sale records before retrying or collecting again.
Separate checkout requests remain separate even for the same phone number;
a confirmed receipt already used by another sale cannot be reused.

The Safaricom receipt becomes the BC payment document number, and the posted
invoice number becomes its external document number. Retrying verifies the
existing receipt's customer, invoice and amount rather than posting it again.
Reversed, duplicate or no-longer-fully-applied receipts require reconciliation
in BC and never trigger automatic replacement payments.
Missing settings, unsupported foreign-currency invoices and BC
posting failures are explicit errors. A payment failure retains the posted BC
invoice link and schedules the sale's normal retry; it must not delete or
recreate that posted invoice. This currently supports local-currency payments
only. No real Safaricom or BC accounting posting is performed by automated
tests; validate the account and permissions in a BC test company before use.

For POS STK payments, the payment record stores Safaricom's payer name alongside
the receipt number if the successful callback provides name fields. Standard
STK callbacks may not include a name; in that case no name is invented. Direct
C2B confirmations separately store any payer name supplied with their receipt.
If a later C2B confirmation matches an already recorded STK receipt, branch and
amount, it can also fill a missing payer name without creating another receipt.

### Direct customer M-Pesa receipts and cash change

In **Business Settings → POS M-Pesa Settings**, enter the Safaricom-approved C2B
receiving shortcode for the selected PayBill or Till type under **Direct M-Pesa
payments (C2B)**, then save before using **Register C2B callbacks**. The C2B
fields switch with the selected type without clearing the other type's saved
numbers. Branch STK store numbers are shown for Till only. While POS credentials
are disabled, callback registration uses the default `.env` type; select that
type to register, or enable and save the POS configuration first. The C2B
number is separate from the STK shortcode and branch store number; confirm with
Safaricom which receiving shortcode appears in confirmations. A shared PayBill
can be registered once with its shared inbox option; authorized branches see
unclaimed receipts and the successful sale claims one atomically. Branch-specific
numbers remain restricted to their registered branch. Registration sends an authenticated request
to Safaricom. Existing production C2B URLs may need to be removed through
Daraja URL Management or Safaricom before registering new ones; reconcile
payments made during the transition. The Daraja app must be approved for C2B and have access to
the receiving number. Enabled business POS credentials are used; otherwise the
default `.env` credentials apply. This does not change STK or subscription URLs.
Only new confirmations are captured; historical statements are not imported.
If registration fails, the server log includes Safaricom's error code, request
ID and error message when supplied. URLs and sensitive parameters in the error
message are redacted; the full response body is not logged.
Registration recognizes Safaricom success response codes `0` and `00000000`.
Confirmation of registration does not itself verify callback delivery.

The callbacks use signed HTTPS URLs. Keep them private and re-register if the
POS host or application signing key changes. Validation alone does not record
money. A valid confirmation stores the receipt, amount, payer details and sale
branch idempotently. Register the same receiving number only once.
Subscriptions and payments already consumed by another sale never appear in
the cashier's receipt search.

On the POS payment screen, a single unused direct M-Pesa receipt with a payer
name and an amount matching the entire sale is selected automatically. The
cashier must verify the payer name with the customer and click **Finalize**;
matching does not submit the sale. Multiple matches require a selection, and a
receipt without a payer name must be verified and selected manually. Use **Find
received payment** to search using the full amount paid, the transaction code,
or at least its last four characters. Results update as the cashier types; a
four-digit number can match either the exact amount or the beginning or end of
a code. Use
**Clear selected payment** to choose another receipt. Only unused receipts for
the authorized sale branch and unclaimed shared PayBill receipts are available.
Selecting one fixes the payment line to its confirmed amount. For a smaller
receipt, use **Multipay / split payment** for the remaining balance.
Users without the business's Admin role can find only today's eligible direct
receipts; users with that role can also find older eligible receipts. Search
returns at most the 25 most recent matches. Confirm the full amount and transaction
code with the customer before selecting a receipt; finalization verifies the
payment amount and business/branch.
An overpayment produces cash change when change posting is enabled (or BC
automatic payment posting is disabled). With automatic posting enabled and the
M-Pesa change switch off, excess is retained in BC instead. Finalization requires
payments minus actual cash change and retained M-Pesa excess to equal the sale
total exactly to the cent. Receipt consumption is
locked inside the sale transaction and rolled back if the sale fails. A receipt
cannot be split across different sales or reused after successful finalization.

#### Optional parent Till callbacks

**Business Settings → Parent Till C2B callbacks** is separate from the existing
PayBill and STK settings. Add each approved parent shortcode with its own Daraja
consumer key and secret; the credentials are encrypted and never used for STK.
Register a parent only after confirming the change with Safaricom and the owner
of any existing callbacks. Registration is an explicit action and can replace
another system's URLs. PayBill registration and routing remain unchanged.
The page's sticky summary shows parent accounts, held payments and accessible
branches while scrolling. Open **Before you connect** beside the title for the
Safaricom verification guidance; **Add parent** goes to the entry form.

An administrator with access to every mapped branch can delete a parent only
when it has no recorded confirmations. Deletion also removes its branch mappings
but does not unregister Safaricom callback URLs. Remove those URLs through
Safaricom first; otherwise later payments sent to them cannot be received here.
Parents with payment history must be retained for reconciliation.

Parent-to-child forwarding and the value of `BusinessShortCode` are not
guaranteed by this application. Confirm them with Safaricom and inspect actual
callbacks before mapping a recipient number to a branch. Map only verified
child recipient values. A new receipt reporting the parent shortcode itself, an
unmapped recipient or an inactive branch is held for an administrator; it is not
shown to cashiers. After independently verifying the payment and its receiving
branch, an authorized administrator can assign a held receipt. If its transaction
code already exists, the parent callback is marked duplicate instead of being
held or creating a second payment, regardless of the recipient or amount. The
original payment retains its existing used or unused status.

The receipt-number database constraint protects against simultaneous STK and
C2B callbacks creating separate usable payments. One payment cannot fund
multiple lines on the same sale, even when one line uses its checkout ID and
another uses its receipt number. If C2B arrives first, a later
STK callback with the same receipt is rejected and logged for reconciliation;
the cashier can use the existing eligible C2B receipt. If Safaricom omits the
phone number, no number is invented; the cashier must enter one at finalization.
Under **Sale → M-Pesa transactions**, business admins and roles granted
**View M-Pesa transactions** can search the business's recorded STK and C2B
payments, including subscription and purchase payments, and see their sale
links. Non-admin users see only their permitted branches; business admins also
see branchless payments and held parent confirmations. Records without a
business ID cannot be attributed safely and are not listed. The date range
defaults to today and uses day/month/year; the confirmed total follows the
filters across all pages, includes held C2B confirmations, and excludes failed
and pending attempts. Filters are collapsed by default. Status, location and
date changes apply automatically;
search applies after four characters and clearing it restores the results for
the other filters. The Filter button also supports manual submission. The page is
exportable to Excel or PDF using the current filters across all pages; exports
identify the applied date range, location, status and search, and respect the
same business and branch permissions as the list. The page is
read-only unless a business admin or a role with both **View M-Pesa transactions**
and **Delete failed M-Pesa transactions** selects failed records for permanent
deletion. Select all applies only to the current page. Records with a receipt,
payment, sale, or other linked record cannot be deleted. Deleting a failed
request prevents later callbacks from updating it; verify its outcome first.
The **Hide failed** status filter hides failed records without deleting them.
Business admins can configure **Automatic failed-transaction cleanup** on the
M-Pesa transactions page. The minimum retention is 1 minute, measured from
the record's last update while failed. When enabled, cleanup runs about every
five minutes and applies the same receipt and linked-record protections as
manual deletion. When disabled, manual deletion remains available. A late
callback cannot update a deleted request, so choose the period with care.
Each deployment must run Laravel's scheduler (`schedule:run`) every minute, or
set up a dedicated cron job to run `php artisan mpesa:prune-failed` every five
minutes from that deployment's application directory. Use the deployment's
PHP binary and web application user, and retain errors in a writable log.
No domain or URL is needed. The command uses a lock if both schedules are active.
Before applying the migrations, reconcile any existing duplicate or repeated
blank M-Pesa receipt numbers; the migration stops instead of deleting records.
No registration, migration, or real payment is initiated by these settings
until an authorized operator takes the corresponding action.

For automatic BC posting of M-Pesa change, enable the M-Pesa change switch and
configure the Cash Payment Method Code as described under Automatic POS payments.
With it on, the full receipt and cash refund are posted and applied. With it off,
the full receipt posts with excess unapplied in BC; no cash is paid out for that
excess. Previously saved retry plans retain their
original allocations, including any unapplied credit. Disabled BC auto-post keeps
the normal local receipt/change flow, but manual M-Pesa change still requires approval.

At finalization, a fetched manual M-Pesa receipt exceeding the **remaining
payable balance** in split payments requires supervisor approval in either
mode. Cash funds change first; cash-funded change alone does not require this
approval. With the M-Pesa switch on, POS asks **Are you giving cash change to the
customer?** **No** or cancellation leaves the sale unposted. **Yes** opens the
supervisor password/PIN popup. With the switch off, POS displays **M-Pesa excess
retained in BC** separately from cash change and opens supervisor approval
directly, without asking about a cash payout. The supervisor must be active, have supervisor
access, and be permitted at the sale location. This check is mandatory even when
the unrelated line-removal/cancellation supervisor setting is off.
The single-use approval expires after 15 minutes and binds the cashier, business,
location, customer, payable total, receipts, payment amounts and the change
disposition. Changing the M-Pesa switch invalidates the approval. Finalization
revalidates it under receipt locks. Changed, expired, reused or revoked approvals
are rejected without consuming the receipt. If a later sale error rolls back the
transaction, obtain fresh approval before retrying. Exact manual payments, STK
payments and change fully funded by cash do not trigger this manual-receipt popup.
No supervisor password or PIN is included in the sale submission.

Apply migrations `2026_12_07_000001_add_pos_c2b_receipts.php` and
`2026_12_10_000002_add_c2b_receiving_setup.php` before activating
the matching POS code. Existing registered callback URLs continue to work.
Confirm the BC payment, refund, dimensions and account
balances in a test company before using overpayments in production.

For each sale:

1. POS locates the mapping for the transaction's POS location.
2. POS resolves the BC customer number from its synchronization mapping.
3. POS resolves the transaction creator to the configured BC salesperson.
4. POS sends the sale to the BC sales codeunit with the POS invoice number as the external document number, the salesperson code, the location code, the cashier's name (stored in BC's **Your Reference** field; the deployment guide shows how to expose it as a filterable **Sold By** column on the Posted Sales Invoices list), and every line with its item number, unit, quantity, price, and discount.
5. The codeunit creates a Sales Order, allocates item tracking when the toggle is on, verifies the posting numbers are free, and posts ship + invoice atomically.
6. BC creates the posted invoice and updates inventory for the mapped location.
7. POS stores the posted invoice number and GUID for printing.

Before the duplicate-posting guard migration, an unconfigured sales codeunit falls back to the standard API, except for routed sales. Once the guard migration is active, BC sales require the updated codeunit exposing `PostSaleV7`; they do not fall back to an unguarded API.

While a sale is finalizing, the POS page shows a live status pill ("Business Central is allocating lot numbers and posting — N lines … 7s") so cashiers see progress instead of a silent spinner. With the guard active, an uncertain BC response holds the sale for reconciliation instead of blindly posting again. If BC returned an error, POS displays its message alongside the hold and reference; correcting that error does not establish whether the sale posted. Keep the displayed reference and do not submit the sale again. Administrators can use **Review unsynced and held sales** in the BC settings to find pending, failed, held, or in-progress saved POS sales and held submissions that rolled back. The page shows the saved POS invoice when available, submitted recovery details when retained, and the read-only BC guard status (extension 1.14.1.0 or later). Submitted item quantities and prices are shown alongside names and codes from the current catalog, which may have changed. Card details are excluded. Submitted details are not necessarily the final calculated sale, and payment status must be checked separately.

With extension **1.16.0.0** or later, guarded posting identifies a sale by its posting key rather than rejecting a different key that shares an invoice number. BC still checks both old and new guards for the same key; an uncertain sale remains held. Different sales can therefore share a BC external document number, so use the posting key and posted BC invoice identity when reconciling, not the external number alone. Guarded posting never deletes another sale's draft based on its external number.

BC also checks the allowed posting date before creating a guard or attempting to post. If it explicitly rejects the date and confirms the posting key, POS shows the BC date error and permits a retry after the date or BC setup is corrected. Other failures and lost or invalid responses can still be uncertain and remain held. Previously held submissions are not automatically released by this update. Publish the extension and update the integration account's **BreMac POS API** permission set before use.

After an uncertain POS submission, the cashier can select **Start a new sale** to clear the current browser form and use a new reference; the original hold remains for review. Do not re-enter the held sale. An administrator may release an eligible held submission in **Review unsynced and held sales** only after independently confirming that BC posting has stopped and no invoice, shipment or payment was posted. The administrator must record the check and explicitly confirm it. BC refuses to release a completed guard or one with a matching posted invoice or shipment; a missing guard alone is not proof of non-posting. Release records an audit entry and retains any encrypted recovery snapshot; an eligible saved sale becomes retryable by the scheduler. BC errors or unclear responses leave the POS hold in place. The BC service account can invoke the release operation directly, so restrict its credentials to the integration and trusted administrators.

Deploy this workflow by building and publishing extension 1.16.0.0, assigning its updated permission set, running the POS migrations (including `2026_12_11_000001_create_bc_sale_guard_resolutions`), and refreshing the production route and view caches. Test the extension and resolution workflow in a BC sandbox before production use.

Extension **1.17.0.0** validates the guarded sale draft in a separate rollback-capable preparation codeunit before invoking sales posting. A below-unit-cost error during line price/discount validation rolls back the draft and removes only that request's incomplete guard. BC returns `rejectedBeforePosting`, the posting key, `price_below_cost`, and the affected item number. POS displays the item code/name and BC's buying-price error, keeps the form for correction, and allows the same reference to be retried with a corrected price. Successful preparation commits the draft before item tracking and posting; later failures may leave that draft and its guard for review. A SOAP fault alone, a lost response, a mismatched reference/item, or an error after preparation is not proof of non-posting and stays held. Existing holds are not automatically cleared based on their error text; verify and resolve them through administrator review.

Extension **1.18.0.0** extends that rollback-confirmed response to all draft
preparation errors (`sale_validation_failed`), not just recognized price
errors. Item tracking allocation and posting-number checks now run inside
that preparation transaction too. The actual sales-posting call remains
outside it: a fault after posting starts or a lost response still needs
review because it might have posted. Duplicate protection is scoped to the
same posting reference; never release an uncertain sale based on error text.

POS and Add Sale show a persistent warning on an item whose discounted net
unit price is below its latest available net purchase cost. Costs and prices
are compared in the selected unit, without VAT. With BC VAT enabled, a fresh
1.18.0.0 VAT import supplies BC's **Last Direct Cost**. Older imports or
standalone POS use the latest received purchase by transaction date, falling
back to the variation's configured purchase cost. This is an advisory snapshot,
not a guarantee that BC will accept the price; BC remains authoritative.
The warning disappears when the price/discount is corrected or the line is
removed.

Add Sale finalization now keeps the form and lines on screen after
a failed submission, including the original reference and file inputs. A
verified rejection shows BC's actual message and affected item, if supplied;
correct or remove that item and post again without administrator release.
Normal successful redirects, including save-and-print, are preserved.
Unconfirmed HTTP responses do not unlock another submission from that form.
Existing local validation errors are shown without turning them into BC holds.
The configured strict/default synchronization policy is unchanged.

Build and sandbox-test **1.18.0.0**, publish it and assign the permission set
before using the expanded BC rejection handling in production. Synchronize VAT
to import Last Direct Cost. The AL rollback regression tests require an
initialized sandbox with a posted item invoice containing a location, branch
dimension and active salesperson, and an allowed work date. They inject
price and other line-validation errors; they do not post test invoices.

The POS invoice number is the primary reference for saved sales. The unique posting key is a one-way hash, not an encoded invoice number; it remains available under **Technical reference for support** and cannot be decoded. The review page accepts either the grouped key or the original ungrouped key. When BC reports a payment-method mismatch, compare the original POS payment, BC payment entry and configured method before correcting anything; do not post the sale or payment again without reconciliation.

Automatic recovery of held **saved POS sales** is disabled by default. After publishing and verifying extension 1.14.2.0 or later, an administrator can enable **Automatically recover verified held sales** in BC settings and save. The migration copies the previous `BUSINESS_CENTRAL_RECOVER_HELD_SALES` environment value for existing settings; thereafter the admin switch takes precedence. Turning it off does not cancel a recovery already in progress. The scheduler normally asks BC's read-only `VerifyPostedSale` operation to verify that the guard is completed, the posted invoice exists, and the complete current sale payload matches the original request. It never uses this operation to create an invoice. If verified, the POS links that invoice and applies any previously saved payment plan through BC's idempotent receipt checks. A changed sale or payment plan, disabled payment posting, unavailable verification operation, or uncertain BC outcome stays held for manual review. Concurrent or stale `posting` attempts are not automatically released.

For a held legacy sale with payments but no saved payment plan, recovery instead requires a previously recorded posted invoice and read-only confirmation that its identity, POS reference, customer and total match, its BC status is Paid, and exactly one matching customer ledger entry is closed with zero remaining. POS accepts BC's existing settlement without posting an invoice or payment; this does not establish that BC and POS payment methods match. A retained settlement marker prevents replay of the historical POS payments. Changed payments or an incomplete or uncertain verification require manual review. BC invoice balances are updated when balance synchronization is enabled, already managing the sale, or required for a direct sale.

In strict mode the POS sale can roll back even though BC posted; these submissions remain for manual reconciliation and are not reconstructed automatically. Neither an absent nor a pending BC guard proves posting has stopped. Do not retry or release a held sale based only on the review screen.

Do not activate the guard migration during live sales or while old POS requests or scheduled BC syncs may still be running: older codeunit operations do not use the guard. Coordinate a maintenance window, stop new posting and drain in-flight requests and syncs, publish and verify the updated BC codeunit, then deploy the matching POS code and migration together. Browser-based guarded sales require HTTPS (or localhost) and session storage. A unique sale identity is generated when the first item is added and reused for posting. Independently opened tabs get separate identities, including for the same cashier and customer. A duplicated tab retains the original identity, so it cannot post that sale twice. A tab opened from another tab may also inherit its identity; open a blank tab or use a link without an opener for an independent sale. Do not clear browser storage while a sale is unresolved. Recovery details use the POS application encryption key: preserve access to the key for unresolved sales when rotating it. Details for committed or locally rejected sales are removed; unresolved details remain until an administrator resolves them.

After POS confirms that a sale was saved, its tab's identity is cleared so the next sale gets a new identity. A copied tab retains its old identity and cannot repost that sale. If the result is uncertain, the identity is retained until the outcome is confirmed or reconciled.

Before deploying the per-tab identity change, stop new sales, drain in-flight submissions, reconcile any uncertain sales and save or resolve unfinished sales, then close old POS and Add Sale tabs. The earlier version used a browser-wide reference; opening a new tab after the upgrade does not automatically adopt that legacy reference. Do not resume a legacy sale as a new sale without checking its outcome. Existing POS recovery snapshots retain their original reference.

An unmapped branch, user, customer, or item creates an explicit synchronization failure. POS does not silently use a default BC warehouse or salesperson.

### Item tracking allocation

Some BC environments enforce item tracking (lot, serial, or package numbers) on items, which normally blocks unattended posting. The Operations Hub BC card has an **Allocate BC item tracking before posting sales** toggle for those environments:

- **On:** every sale posting (Post, Post & Print, and the POS complete-sale flow all use the same sale synchronization) asks the BC sales codeunit to allocate tracking before posting. Tracked lines consume open positive stock at the sale location first-expiry-first (FEFO), then undated stock in entry order. Untracked items are unaffected. If tracked stock is insufficient, BC returns a clear error and nothing posts.
- **Off (default):** the sale payload requests no allocation and posting behaves exactly as before. Leave it off when BC items carry no Item Tracking Code.

The toggle requires the BreMac POS sales codeunit web service (extension version 1.3.0.0 or later).

## Synchronization frequency

In **System settings → Business Central sync**, set the automatic sync interval
in minutes (minimum 1), set the daily full-sync time in East Africa Time (EAT),
and enable the switch. New and existing installations default to enabled every
minute with a full sync at 03:15 EAT. Laravel's scheduler must still be configured
to run every minute on the server; see the [scheduler setup](../integrations/business-central/README.md#scheduler).
Apply migrations `2026_12_14_000001_add_business_central_sync_schedule_settings`
and `2026_12_14_000002_add_business_central_full_sync_time` before saving the
new settings.
The interval is measured from the start of the last scheduled delta run. If a
run is missed, it starts on the next scheduler tick. Switching automatic sync
off also stops the nightly full reconciliation and retries of eligible pending
sales; manual sync and normal sale posting remain available, and a run already
in progress continues. Overlapping manual and scheduled syncs are prevented;
multi-server installations must share the sync lock filesystem and cache.

To run a manual delta sync regardless of the switch:

```bash
php artisan business-central:sync
```

Every run after the first synchronizes **changes only**: items, customers, vendors, and purchase invoices are fetched with a `lastModifiedDateTime` filter based on the last successful sync (with a 30-minute overlap for clock differences), so unchanged records are neither downloaded nor reprocessed. Salespeople, inventory, and pending sales are always processed in full because they are small or require complete state. While automatic sync is enabled, a daily full run at the configured EAT time reconciles anything a delta pass cannot see, such as records deleted in BC, and a full item pass also runs automatically after branch mappings change.

Inventory reconciliation updates each item's stock and purchase layer together
in a short transaction, retrying database deadlocks up to three times. If an
item fails, earlier items remain updated, the location records the error, and
the next run reconciles it again. With multiple locations, other locations are
still attempted. Scheduled sync is polling, not an immediate BC stock-change
notification.

The command synchronizes:

1. Items (with units of measure)
2. Customers (with BC location codes)
3. Vendors
4. Purchase invoices
5. Salespeople
6. Inventory for every enabled branch mapping
7. Pending or retryable finalized sales
8. Add Sale and eligible POS invoice balances from BC customer ledger entries (including previously checked closed invoices)

Use **Save and sync now** to run it immediately after changing configuration.

## Failure handling

POS sales remain saved if BC is temporarily unavailable. The integration records the failure and retries safe cases from the scheduler. With **Require BC posting before completing a POS sale** enabled, a BC error cancels the sale instead.

Duplicate protection includes:

- A persistent local-to-BC sale mapping
- POS invoice number as BC external document number
- A posted-invoice lookup before invoice creation that ignores zero-amount gap-filler documents
- No automatic HTTP retries for non-idempotent invoice POST requests
- Cleanup attempts for partially created draft documents

### Self-healing

The integration recovers from the common after-effects of a restored or rebuilt BC environment without reconfiguration:

- A **recreated company** (same name, new GUID) is re-resolved by name automatically and the fresh GUID is saved.
- **Inventory reads** fall back to the extension's auto-registered API route when the configured URL stops responding.
- **Salespeople** are read from the extension's `posSalespeople` API when no OData URL is configured.
- **Posted number series collisions** ("its ID ... is already assigned to a record") are skipped automatically; posting continues with the next free number.
- **Empty gap-filler invoices** left by deleted drafts are never matched or printed as the posted POS sale.

## Operational checks

**Save and sync now** saves the settings, starts the synchronization as a background process, and shows live progress in the Business Central card: a percentage ring, the current step, a `changes only`/`full sync` badge, an elapsed timer, and one chip per stage (Items, Customers, Vendors, Purchase invoices, Salespeople, Inventory, POS sales) that turns green with its record count as it completes. On success the panel shows the full summary; on failure it shows the BC error and marks the failing stage. The run continues even if the page is closed — reopening the card re-attaches the live view. Manual and scheduled runs never overlap; whichever starts second skips with a notice.

After enabling:

1. Create a test item in BC and confirm it appears in POS.
2. Add inventory to two BC locations and confirm each POS branch shows only its mapped quantity.
3. Synchronize a BC customer and use it in a POS test sale.
4. Synchronize a BC vendor and confirm it appears as a POS supplier.
5. Map the test POS user to a BC salesperson.
6. Finalize one sale in each POS branch.
7. Confirm each BC posted invoice has the expected salesperson and each line has the expected location.
8. Confirm BC inventory decreases only in that location.

## Troubleshooting

### Integration card is unavailable

Confirm the Business Central migrations have run and clear application/view caches.

### BC location cannot be resolved

Confirm the code in Operations Hub exactly matches the BC Location Code and that the integration account can read the standard `locations` API.

### New product does not appear

Confirm the scheduler is running, the item has a number, and the integration account can read items in the configured company.

### Sale remains failed

Confirm:

- The POS branch is mapped.
- The POS customer came from BC and has a synchronized mapping.
- The POS user who created the sale is mapped to an active BC salesperson.
- Every sold SKU exists in BC.
- The integration account can create and post sales documents.

Check `storage/logs/laravel.log` for the transaction ID and BC response.

### "You must assign a lot number for item ..."

The BC item is lot-tracked but **Allocate BC item tracking before posting sales** is off. Enable the toggle and retry the sale. If the error changes to "no available tracked stock", the mapped BC location has no remaining lot-tracked quantity for that item.

### A sale posted but the printed invoice is empty or zero

The print resolved a BC gap-filler document instead of the real invoice. Update the extension to 1.4.1.0 or later; the posted sale with its amount is then matched automatically.

### Settings keep reverting after saving

The Operations Hub form posts every field it was loaded with. Always reload the dashboard before editing BC settings so a stale form does not restore old values (for example an outdated company selection).

## Technical deployment

See [the AL extension deployment guide](../integrations/business-central/README.md).
