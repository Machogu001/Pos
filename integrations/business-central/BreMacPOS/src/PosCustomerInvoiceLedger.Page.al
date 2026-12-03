page 50608 "BreMac POS Invoice Ledger"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posCustomerInvoiceLedger';
    EntitySetName = 'posCustomerInvoiceLedgers';
    SourceTable = "Cust. Ledger Entry";
    SourceTableView = sorting("Entry No.") where("Document Type" = const(Invoice));
    DataAccessIntent = ReadOnly;
    Editable = false;
    InsertAllowed = false;
    ModifyAllowed = false;
    DeleteAllowed = false;
    ODataKeyFields = SystemId;

    layout
    {
        area(Content)
        {
            repeater(Entries)
            {
                field(id; Rec.SystemId) { Caption = 'Id'; }
                field(customerNumber; Rec."Customer No.") { Caption = 'Customer Number'; }
                field(documentNumber; Rec."Document No.") { Caption = 'Document Number'; }
                field(amount; Rec.Amount) { Caption = 'Amount'; }
                field(remainingAmount; Rec."Remaining Amount") { Caption = 'Remaining Amount'; }
                field(open; Rec.Open) { Caption = 'Open'; }
            }
        }
    }

    trigger OnAfterGetRecord()
    begin
        Rec.CalcFields(Amount, "Remaining Amount");
    end;
}
