pageextension 50121 PostedSalesInvoiceListExt extends "Posted Sales Invoices"
{
    layout
    {
        //Pos User Name
        addlast(Control1)
        {
            field(BreMacSoldBy; Rec."Your Reference")
            {
                ApplicationArea = All;
                Caption = 'Sold By';
                ToolTip = 'Specifies the POS user who made the sale, carried on the document''s Your Reference field.';
                //Pos User Name
            }
        }
        addbefore("Location Code")
        {
            field("Cash Sale Order"; Rec."Cash Sale Order")
            {
                Editable = false;
                ApplicationArea = all;
            }
            field("branch code"; Rec."branch code")
            {
                ApplicationArea = all;
            }
            field("CU Invoice Number"; "CU Invoice Number")
            {
                ApplicationArea = all;
            }
            field("VAT Registration No."; "VAT Registration No.")
            {
                ApplicationArea = all;
            }




        }

        modify("Payment Terms Code")
        {
            Visible = true;
        }

        moveafter("Currency Code"; "Payment Terms Code")
        addafter("Shortcut Dimension 1 Code")
        {
            field("Invoice Posted"; Rec."Invoice Posted")
            {
                ApplicationArea = all;
            }
            field("Cleared By Name"; Rec."Cleared By Name")
            {
                ApplicationArea = all;
            }
            field("Cleared By Phone No"; Rec."Cleared By Phone No")
            {
                ApplicationArea = all;
            }
            field("Clearance Status"; Rec."Clearance Status")
            {
                ApplicationArea = all;
            }
            field("Time Cleared"; Rec."Time Cleared")
            {
                ApplicationArea = all;
            }
        }
        modify("Shortcut Dimension 1 Code")
        {
            Visible = true;
        }
        modify("Posting Date")
        {
            Visible = true;
        }
        moveafter("Location Code"; "Shortcut Dimension 1 Code")
        moveafter("Currency Code"; "Posting Date")
    }
    actions
    {
        addbefore(Print)
        {


            action("Print Invoice")
            {
                ApplicationArea = Basic, Suite;
                Caption = '&Print';
                Ellipsis = true;
                Image = Print;
                Promoted = true;
                PromotedCategory = Report;
                trigger OnAction()
                var
                    SalesInvHeader: Record "Sales Invoice Header";
                    InvoiceHeader: report "Philmed Sales - Invoice";
                    CashSale: report "Philmed Cash Sales - Invoice";
                    CRL: Record "Custom Report Layout";
                    Customer: Record Customer;


                begin

                    Customer.Reset();
                    Customer.SetRange("No.", Rec."Sell-to Customer No.");
                    if Customer.Find('-') then begin
                        if Customer."Cash Sale Customer" = false then begin
                            SalesInvHeader.SetRange("No.", Rec."No.");
                            CashSale.SetTableView(SalesInvHeader);
                            CashSale.Run()
                        end else

                            if Customer."Cash Sale Customer" = true then begin
                                SalesInvHeader.SetRange("No.", Rec."No.");
                                InvoiceHeader.SetTableView(SalesInvHeader);
                                InvoiceHeader.Run();

                            end
                            else begin
                                SalesInvHeader := Rec;
                                CurrPage.SetSelectionFilter(SalesInvHeader);
                                SalesInvHeader.PrintRecords(true);
                            end;
                    end;

                    //Error('');
                end;

            }
            action(SyncEtims)
            {
                ApplicationArea = Basic, Suite;
                Caption = 'Sync Etims';
                Ellipsis = true;
                Image = Setup;
                Promoted = true;
                PromotedCategory = Report;
                trigger OnAction()
                var
                    SalesInvHeader: Record "Sales Invoice Header";
                    InvoiceHeader: report "Philmed Sales - Invoice";
                    CashSale: report "Philmed Cash Sales - Invoice";
                    CRL: Record "Custom Report Layout";
                    Customer: Record Customer;
                    URL: Text;
                    EtimsCodeunit: Codeunit ETimsWebService;

                begin
                    EtimsCodeunit.AutomaticallyPushSales(Rec."No.");
                end;

            }
            action(EtimsLogEntries)
            {
                ApplicationArea = Basic, Suite;
                Caption = 'Etims Log Entries';
                Ellipsis = true;
                Image = LogSetup;
                Promoted = true;
                PromotedCategory = Report;
                RunObject = Page "Etims Log Entries";
            }
        }
        modify(Print)
        {
            Visible = false;

        }


        modify(Email)
        {
            trigger OnBeforeAction()
            var
                myInt: Integer;
                lvUserSetup: Record "User Setup";
            begin
                if lvUserSetup.get(UserId) then
                    if not lvUserSetup."Modify Customers" then
                        error('You do not have permission to email sales invoice');
            end;
        }


        modify(SendCustom)
        {
            trigger OnBeforeAction()
            var
                myInt: Integer;
                lvUserSetup: Record "User Setup";
            begin
                if lvUserSetup.get(UserId) then
                    if not lvUserSetup."Modify Customers" then
                        error('You do not have permission to email sales invoice');
            end;
        }



        modify(AttachAsPDF)
        {
            trigger OnBeforeAction()
            var
                myInt: Integer;
                lvUserSetup: Record "User Setup";
            begin
                if lvUserSetup.get(UserId) then
                    if not lvUserSetup."Modify Customers" then
                        error('You do not have permission to email sales invoice');
            end;
        }



    }


    trigger OnOpenPage()
    var
        lvUserSetup: Record "User Setup";

    begin
        if lvUserSetup.get(UserId) then
            if not lvUserSetup."View Posted Sales Invoice" then
                error('You do not have permission to view posted sales invoice');
    end;


}
pageextension 50147 PostedSalesInvoiceLinesExt extends "Posted Sales Invoice Subform"
{
    layout
    {
        addbefore("Description 2")
        {
            field("Document No."; Rec."Document No.")
            {
                Editable = false;
                ApplicationArea = all;
            }



        }
        modify("Location Code")
        {
            Visible = true;
        }

    }

}
pageextension 50148 PostedCrInvoiceLinesExt extends "Posted Sales Credit Memo Lines"
{
    layout
    {
        addbefore(Description)
        {
            field("Document_No."; Rec."Document No.")
            {
                Editable = false;
                ApplicationArea = all;
            }
            field("Document Date"; Rec."Document Date")
            {
                ApplicationArea = All;
            }
            field("Applies to Doc No"; Rec."Applies to Doc No")
            {
                ApplicationArea = All;
            }
            field("Reason Code"; Rec."Reason Code")
            {
                ApplicationArea = All;
            }
        }

    }

}
pageextension 50149 PostedCrSaleLinesExt extends "Posted Sales Credit Memo"
{
    layout
    {
        addbefore("Salesperson Code")
        {

            field("CU Invoice Number"; "CU Invoice Number")
            {
                ApplicationArea = all;
                Editable = false;

            }
            field("LPO No."; Rec."LPO No.")
            {
                ApplicationArea = all;
                Editable = false;
            }
            field("Posted to Etims"; "Posted to Etims")
            {
                ApplicationArea = all;
                Editable = false;

            }
            field("CN Posted"; Rec."CN Posted")
            {
                ApplicationArea = all;
            }
            field("Total Cost"; Rec."Total Cost")
            {
                ApplicationArea = all;
            }
            field("Kra QR Code"; "KRA QR Code")
            {
                ApplicationArea = all;
                Editable = false;

            }


        }
        modify("Shortcut Dimension 1 Code")
        {
            Visible = true;
        }
        modify("Posting Date")
        {
            Visible = true;
        }
        moveafter("Location Code"; "Shortcut Dimension 1 Code")
        moveafter("Currency Code"; "Posting Date")

    }

}


pageextension 50221 "Posted Sales Invoice Linesext" extends "Posted Sales Invoice Lines"
{
    layout
    {
        addafter("Document No.")
        {
            field("Posting Date"; Rec."Posting Date")
            {
                ApplicationArea = All;
                Editable = false;
            }
        }
    }
}
