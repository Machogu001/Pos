permissionset 50600 "BreMac POS API"
{
    Assignable = true;
    Caption = 'BreMac POS API';

    Permissions =
        tabledata Customer = R,
        tabledata "Cust. Ledger Entry" = R,
        tabledata "Payment Method" = R,
        tabledata "Source Code Setup" = R,
        tabledata "Gen. Journal Line" = RIMD,
        codeunit "Gen. Jnl.-Post Line" = X,
        tabledata "Detailed Cust. Ledg. Entry" = R,
        tabledata "Custom Report Selection" = R,
        tabledata "Default Dimension" = R,
        tabledata "General Ledger Setup" = R,
        tabledata Currency = R,
        tabledata "Sales & Receivables Setup" = R,
        tabledata Item = R,
        tabledata "VAT Posting Setup" = R,
        tabledata "Item Ledger Entry" = R,
        tabledata "Item Unit of Measure" = R,
        tabledata Location = R,
        tabledata "No. Series" = R,
        tabledata "No. Series Line" = RM,
        tabledata "Report Selections" = R,
        tabledata "Reservation Entry" = RIMD,
        tabledata "Sales Shipment Header" = R,
        tabledata "Salesperson/Purchaser" = R,
        tabledata "BreMac POS Post Guard" = RIMD,
        tabledata "BreMac POS Sale Guard" = RIMD,
        page "BreMac POS Customer Locations" = X,
        page "BreMac POS Inventory Entries" = X,
        page "BreMac POS Item Units" = X,
        page "BreMac POS Item Barcodes" = X,
        page "BreMac POS Locations" = X,
        page "BreMac POS Invoice Ledger" = X,
        page "BreMac POS Salespeople" = X,
        codeunit "BreMac POS Integration" = X,
        codeunit "BreMac POS Sale Preparation" = X,
        codeunit "BreMac POS Sales Integration" = X;
}
