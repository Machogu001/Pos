pageextension 50607 "BreMac Posted Sales Invoices" extends "Posted Sales Invoices"
{
    layout
    {
        addlast(Control1)
        {
            field("Your Reference"; Rec."Your Reference")
            {
                ApplicationArea = All;
                Caption = 'POS Cashier';
                ToolTip = 'Specifies the POS user who made the sale, carried on the document''s Your Reference field.';
                Visible = true;
            }
        }
    }
}
