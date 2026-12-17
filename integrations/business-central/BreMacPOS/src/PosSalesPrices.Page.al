page 50600 "BreMac POS Sales Prices"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posSalesPrice';
    EntitySetName = 'posSalesPrices';
    SourceTable = "Sales Price";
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
            repeater(Prices)
            {
                field(id; Rec.SystemId) { }
                field(itemNumber; Rec."Item No.") { }
                field(salesType; Rec."Sales Type") { }
                field(salesTypeValue; SalesTypeValue) { }
                field(salesCode; Rec."Sales Code") { }
                field(currencyCode; Rec."Currency Code") { }
                field(startingDate; Rec."Starting Date") { }
                field(endingDate; Rec."Ending Date") { }
                field(minimumQuantity; Rec."Minimum Quantity") { }
                field(unitOfMeasureCode; Rec."Unit of Measure Code") { }
                field(variantCode; Rec."Variant Code") { }
                field(unitPrice; Rec."Unit Price") { }
                field(priceIncludesVat; Rec."Price Includes VAT") { }
                field(vatBusinessPostingGroupPrice; Rec."VAT Bus. Posting Gr. (Price)") { }
                field(allowLineDiscount; Rec."Allow Line Disc.") { }
                field(allowInvoiceDiscount; Rec."Allow Invoice Disc.") { }
                field(lastModifiedDateTime; Rec.SystemModifiedAt) { }
            }
        }
    }

    trigger OnOpenPage()
    var
        PriceCalculationMgt: Codeunit "Price Calculation Mgt.";
    begin
        if PriceCalculationMgt.IsExtendedPriceCalculationEnabled() then
            Error('Extended price calculation is enabled. The legacy Sales Price API cannot represent active BC price lists.');
    end;

    trigger OnAfterGetRecord()
    begin
        SalesTypeValue := Rec."Sales Type".AsInteger();
    end;

    var
        SalesTypeValue: Integer;
}
