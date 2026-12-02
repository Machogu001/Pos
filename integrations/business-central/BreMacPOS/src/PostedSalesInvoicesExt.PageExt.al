pageextension 50607 "BreMac Posted Sales Invoices" extends "Posted Sales Invoices"
{
    layout
    {
        // Coexists with other page extensions on this list (e.g. the host
        // environment's PostedSalesInvoiceListExt): the control name is
        // prefixed so it can never collide with another extension's
        // controls, and it anchors to the repeater rather than to a field
        // another extension may move or hide.
        addlast(Control1)
        {
            field(BreMacSoldBy; Rec."Your Reference")
            {
                ApplicationArea = All;
                Caption = 'Sold By';
                ToolTip = 'Specifies the POS user who made the sale, carried on the document''s Your Reference field.';
                Visible = true;
            }
        }
    }
}
