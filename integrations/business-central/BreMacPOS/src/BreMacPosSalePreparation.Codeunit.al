codeunit 50604 "BreMac POS Sale Preparation"
{
    var
        Integration: Codeunit "BreMac POS Sales Integration";
        SaleJson: Text;
        DraftNo: Code[20];

    trigger OnRun()
    begin
        Integration.PrepareGuardedSale(SaleJson, DraftNo);
    end;

    procedure SetSale(Value: Text)
    begin
        SaleJson := Value;
    end;

    procedure GetDraftNo(): Code[20]
    begin
        exit(DraftNo);
    end;

    procedure GetPriceItem(var ItemNumber: Code[20]; var ItemDescription: Text)
    begin
        Integration.GetPriceValidationItem(ItemNumber, ItemDescription);
    end;
}
