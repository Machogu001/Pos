page 50603 "BreMac POS Price List Lines"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posPriceListLine';
    EntitySetName = 'posPriceListLines';
    SourceTable = "Price List Line";
    SourceTableView = where("Price Type" = const(Sale), Status = const(Active));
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
                field(priceListCode; Rec."Price List Code") { }
                field(lineNumber; Rec."Line No.") { }
                field(sourceTypeValue; SourceTypeValue) { }
                field(sourceNumber; Rec."Source No.") { }
                field(parentSourceNumber; Rec."Parent Source No.") { }
                field(sourceId; Rec."Source ID") { }
                field(sourceGroupValue; SourceGroupValue) { }
                field(assetTypeValue; AssetTypeValue) { }
                field(assetNumber; Rec."Asset No.") { }
                field(assetId; Rec."Asset ID") { }
                field(variantCode; Rec."Variant Code") { }
                field(currencyCode; Rec."Currency Code") { }
                field(startingDate; Rec."Starting Date") { }
                field(endingDate; Rec."Ending Date") { }
                field(minimumQuantity; Rec."Minimum Quantity") { }
                field(unitOfMeasureCode; Rec."Unit of Measure Code") { }
                field(amountTypeValue; AmountTypeValue) { }
                field(unitPrice; Rec."Unit Price") { }
                field(lineDiscountPercent; Rec."Line Discount %") { }
                field(allowLineDiscount; Rec."Allow Line Disc.") { }
                field(allowInvoiceDiscount; Rec."Allow Invoice Disc.") { }
                field(priceIncludesVat; Rec."Price Includes VAT") { }
                field(vatBusinessPostingGroupPrice; Rec."VAT Bus. Posting Gr. (Price)") { }
                field(vatProductPostingGroup; Rec."VAT Prod. Posting Group") { }
                field(lastModifiedDateTime; Rec.SystemModifiedAt) { }
            }
        }
    }

    trigger OnAfterGetRecord()
    begin
        SourceTypeValue := Rec."Source Type".AsInteger();
        SourceGroupValue := Rec."Source Group".AsInteger();
        AssetTypeValue := Rec."Asset Type".AsInteger();
        AmountTypeValue := Rec."Amount Type".AsInteger();
    end;

    var
        SourceTypeValue: Integer;
        SourceGroupValue: Integer;
        AssetTypeValue: Integer;
        AmountTypeValue: Integer;
}
