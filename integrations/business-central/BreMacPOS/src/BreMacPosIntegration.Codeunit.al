codeunit 50601 "BreMac POS Integration"
{
    procedure GetPromotionTableFields(TableId: Integer): Text
    var
        AllObjWithCaption: Record AllObjWithCaption;
        TableRef: RecordRef;
        PromotionField: FieldRef;
        Result: JsonObject;
        Fields: JsonArray;
        FieldInfo: JsonObject;
        TableName: Text;
        Response: Text;
        Index: Integer;
    begin
        if not AllObjWithCaption.Get(AllObjWithCaption."Object Type"::Table, TableId) then
            Error('BC promotion table %1 does not exist.', TableId);
        TableName := UpperCase(AllObjWithCaption."Object Name");
        if (StrPos(TableName, 'BONUS') = 0) and (StrPos(TableName, 'GIFT') = 0) and
           (StrPos(TableName, 'PROMO') = 0) and (StrPos(TableName, 'REWARD') = 0) and
           (StrPos(TableName, 'OFFER') = 0)
        then
            Error('BC table %1 is not a promotion table candidate.', TableId);
        TableRef.Open(TableId);
        for Index := 1 to TableRef.FieldCount do begin
            PromotionField := TableRef.FieldIndex(Index);
            Clear(FieldInfo);
            FieldInfo.Add('id', PromotionField.Number);
            FieldInfo.Add('name', PromotionField.Name);
            FieldInfo.Add('type', Format(PromotionField.Type));
            Fields.Add(FieldInfo);
        end;
        Result.Add('success', true);
        Result.Add('id', TableId);
        Result.Add('name', AllObjWithCaption."Object Name");
        Result.Add('hasRows', not TableRef.IsEmpty());
        Result.Add('fields', Fields);
        TableRef.Close();
        Result.WriteTo(Response);
        exit(Response);
    end;

    procedure GetPromotionTableCandidates(): Text
    var
        AllObjWithCaption: Record AllObjWithCaption;
        Result: JsonObject;
        Tables: JsonArray;
        TableInfo: JsonObject;
        TableName: Text;
        Response: Text;
    begin
        AllObjWithCaption.SetRange("Object Type", AllObjWithCaption."Object Type"::Table);
        if AllObjWithCaption.FindSet() then
            repeat
                TableName := UpperCase(AllObjWithCaption."Object Name");
                if (StrPos(TableName, 'BONUS') > 0) or (StrPos(TableName, 'GIFT') > 0) or
                   (StrPos(TableName, 'PROMO') > 0) or (StrPos(TableName, 'REWARD') > 0) or
                   (StrPos(TableName, 'OFFER') > 0)
                then begin
                    Clear(TableInfo);
                    TableInfo.Add('id', AllObjWithCaption."Object ID");
                    TableInfo.Add('name', AllObjWithCaption."Object Name");
                    Tables.Add(TableInfo);
                end;
            until AllObjWithCaption.Next() = 0;
        Result.Add('success', true);
        Result.Add('tables', Tables);
        Result.WriteTo(Response);
        exit(Response);
    end;

    procedure GetPromotionConfiguration(): Text
    var
        BonusTable: RecordRef;
        DatedBonusTable: RecordRef;
        GiftTable: RecordRef;
        ItemGiftTable: RecordRef;
        Result: JsonObject;
        Row: JsonObject;
        BonusRules: JsonArray;
        GiftRules: JsonArray;
        GiftItems: Dictionary of [Text, Boolean];
        Response: Text;
        ItemCode: Text;
        UnitCode: Text;
        EntryNumber: Integer;
        LowerLimit: Decimal;
        UpperLimit: Decimal;
        Quantity: Decimal;
        StartingDate: Date;
        EndingDate: Date;
        HasBonusTable: Boolean;
        HasDatedBonusTable: Boolean;
        HasGiftTable: Boolean;
        HasItemGiftTable: Boolean;
        DatedCashGiftTable: Boolean;
    begin
        HasBonusTable := OpenPromotionTable('Item Bonus', BonusTable);
        HasDatedBonusTable := OpenPromotionTable('Bonus Set up', DatedBonusTable);
        if HasDatedBonusTable then begin
            CheckPromotionField(DatedBonusTable, 1, 'Item Code', FieldType::Code);
            CheckPromotionField(DatedBonusTable, 2, 'Entry No.', FieldType::Integer);
            CheckPromotionField(DatedBonusTable, 3, 'Lower Limit', FieldType::Decimal);
            CheckPromotionField(DatedBonusTable, 4, 'Upper Limit', FieldType::Decimal);
            CheckPromotionField(DatedBonusTable, 5, 'Bonus', FieldType::Decimal);
            CheckPromotionField(DatedBonusTable, 10, 'unit of Measure', FieldType::Code);
            CheckPromotionField(DatedBonusTable, 11, 'start date', FieldType::Date);
            CheckPromotionField(DatedBonusTable, 12, 'end date', FieldType::Date);
            if DatedBonusTable.FindSet() then
                repeat
                    Clear(Row);
                    ItemCode := DatedBonusTable.Field(1).Value;
                    EntryNumber := DatedBonusTable.Field(2).Value;
                    LowerLimit := DatedBonusTable.Field(3).Value;
                    UpperLimit := DatedBonusTable.Field(4).Value;
                    Quantity := DatedBonusTable.Field(5).Value;
                    UnitCode := DatedBonusTable.Field(10).Value;
                    StartingDate := DatedBonusTable.Field(11).Value;
                    EndingDate := DatedBonusTable.Field(12).Value;
                    Row.Add('itemNumber', ItemCode);
                    Row.Add('entryNumber', EntryNumber);
                    Row.Add('minimumQuantity', LowerLimit);
                    Row.Add('maximumQuantity', UpperLimit);
                    Row.Add('bonusQuantity', Quantity);
                    Row.Add('unitOfMeasureCode', UnitCode);
                    Row.Add('startingDate', Format(StartingDate, 0, 9));
                    Row.Add('endingDate', Format(EndingDate, 0, 9));
                    BonusRules.Add(Row);
                until DatedBonusTable.Next() = 0;
            DatedBonusTable.Close();
        end;
        if HasBonusTable then begin
            CheckPromotionField(BonusTable, 1, 'Item Code', FieldType::Code);
            CheckPromotionField(BonusTable, 2, 'Entry No.', FieldType::Integer);
            CheckPromotionField(BonusTable, 3, 'Lower Limit', FieldType::Decimal);
            CheckPromotionField(BonusTable, 4, 'Upper Limit', FieldType::Decimal);
            CheckPromotionField(BonusTable, 5, 'Bonus', FieldType::Decimal);
            if BonusTable.FindSet() then
                repeat
                    Clear(Row);
                    ItemCode := BonusTable.Field(1).Value;
                    EntryNumber := BonusTable.Field(2).Value;
                    LowerLimit := BonusTable.Field(3).Value;
                    UpperLimit := BonusTable.Field(4).Value;
                    Quantity := BonusTable.Field(5).Value;
                    Row.Add('itemNumber', ItemCode);
                    Row.Add('entryNumber', EntryNumber);
                    Row.Add('minimumQuantity', LowerLimit);
                    Row.Add('maximumQuantity', UpperLimit);
                    Row.Add('bonusQuantity', Quantity);
                    BonusRules.Add(Row);
                until BonusTable.Next() = 0;
            BonusTable.Close();
        end;
        HasBonusTable := HasBonusTable or HasDatedBonusTable;

        HasItemGiftTable := OpenPromotionTable('Gift Setup', ItemGiftTable);
        if HasItemGiftTable then begin
            CheckPromotionField(ItemGiftTable, 1, 'Item Code', FieldType::Code);
            CheckPromotionField(ItemGiftTable, 2, 'Entry No.', FieldType::Integer);
            CheckPromotionField(ItemGiftTable, 3, 'Lower Limit', FieldType::Decimal);
            CheckPromotionField(ItemGiftTable, 4, 'Upper Limit', FieldType::Decimal);
            CheckPromotionField(ItemGiftTable, 7, 'GIFT Item Code', FieldType::Code);
            CheckPromotionField(ItemGiftTable, 9, 'Gift Quantity', FieldType::Decimal);
            CheckPromotionField(ItemGiftTable, 10, 'unit of Measure', FieldType::Code);
            CheckPromotionField(ItemGiftTable, 11, 'start date', FieldType::Date);
            CheckPromotionField(ItemGiftTable, 12, 'end date', FieldType::Date);
            if ItemGiftTable.FindSet() then
                repeat
                    ItemCode := ItemGiftTable.Field(1).Value;
                    if not GiftItems.ContainsKey(ItemCode) then begin
                        GiftItems.Add(ItemCode, true);
                        Clear(Row);
                        Row.Add('unsupportedType', 'itemGift');
                        Row.Add('itemNumber', ItemCode);
                        GiftRules.Add(Row);
                    end;
                until ItemGiftTable.Next() = 0;
            ItemGiftTable.Close();
        end;
        HasGiftTable := OpenPromotionTable('Cash Sale Gift Item', GiftTable);
        if HasGiftTable then begin
            if not GiftTable.FieldExist(1) then
                Error('BC promotion table %1 is missing field %2.', GiftTable.Number, 1);
            DatedCashGiftTable := GiftTable.Field(1).Name = 'Lower Sale Limit (LCY)';
            if DatedCashGiftTable then begin
                CheckPromotionField(GiftTable, 1, 'Lower Sale Limit (LCY)', FieldType::Decimal);
                CheckPromotionField(GiftTable, 17, 'Upper Sale Limit (LCY)', FieldType::Decimal);
                CheckPromotionField(GiftTable, 7, 'start date', FieldType::Date);
                CheckPromotionField(GiftTable, 8, 'end date', FieldType::Date);
            end else begin
                CheckPromotionField(GiftTable, 1, 'Minimum Amount (LCY)', FieldType::Decimal);
                CheckPromotionField(GiftTable, 21, 'Maximum Amount (LCY)', FieldType::Decimal);
            end;
            CheckPromotionField(GiftTable, 2, 'Line No.', FieldType::Integer);
            CheckPromotionField(GiftTable, 3, 'Item Code', FieldType::Code);
            CheckPromotionField(GiftTable, 5, 'Unit of Measure Code', FieldType::Code);
            CheckPromotionField(GiftTable, 6, 'Quantity', FieldType::Decimal);
            if DatedCashGiftTable and not GiftTable.IsEmpty() then begin
                Clear(Row);
                Row.Add('unsupportedType', 'datedCashGift');
                GiftRules.Add(Row);
            end;
            if not DatedCashGiftTable and GiftTable.FindSet() then
                repeat
                    Clear(Row);
                    ItemCode := GiftTable.Field(3).Value;
                    UnitCode := GiftTable.Field(5).Value;
                    EntryNumber := GiftTable.Field(2).Value;
                    LowerLimit := GiftTable.Field(1).Value;
                    UpperLimit := GiftTable.Field(21).Value;
                    Quantity := GiftTable.Field(6).Value;
                    Row.Add('itemNumber', ItemCode);
                    Row.Add('unitOfMeasureCode', UnitCode);
                    Row.Add('lineNumber', EntryNumber);
                    Row.Add('minimumAmount', LowerLimit);
                    Row.Add('maximumAmount', UpperLimit);
                    Row.Add('quantity', Quantity);
                    GiftRules.Add(Row);
                until GiftTable.Next() = 0;
            GiftTable.Close();
        end;
        HasGiftTable := HasGiftTable or HasItemGiftTable;
        Result.Add('success', true);
        Result.Add('hasBonusTable', HasBonusTable);
        Result.Add('bonusRules', BonusRules);
        Result.Add('hasGiftTable', HasGiftTable);
        Result.Add('giftRules', GiftRules);
        Result.WriteTo(Response);
        exit(Response);
    end;

    local procedure OpenPromotionTable(ExpectedName: Text; var PromotionTable: RecordRef): Boolean
    var
        AllObjWithCaption: Record AllObjWithCaption;
        FoundTableId: Integer;
    begin
        AllObjWithCaption.SetRange("Object Type", AllObjWithCaption."Object Type"::Table);
        AllObjWithCaption.SetRange("Object Name", ExpectedName);
        if not AllObjWithCaption.FindFirst() then
            exit(false);
        FoundTableId := AllObjWithCaption."Object ID";
        if AllObjWithCaption.Next() <> 0 then
            Error('More than one BC promotion table is named "%1".', ExpectedName);
        PromotionTable.Open(FoundTableId);
        exit(true);
    end;

    local procedure CheckPromotionField(PromotionTable: RecordRef; FieldId: Integer; ExpectedName: Text; ExpectedType: FieldType)
    var
        PromotionField: FieldRef;
    begin
        if not PromotionTable.FieldExist(FieldId) then
            Error('BC promotion table %1 is missing field %2.', PromotionTable.Number, FieldId);
        PromotionField := PromotionTable.Field(FieldId);
        if (PromotionField.Name <> ExpectedName) or (PromotionField.Type <> ExpectedType) then
            Error('BC promotion table %1 field %2 is "%3" (%4); expected "%5" (%6).',
                PromotionTable.Number, FieldId, PromotionField.Name, PromotionField.Type, ExpectedName, ExpectedType);
    end;

    procedure GetVatConfiguration(): Text
    var
        Item: Record Item;
        Customer: Record Customer;
        BillToCustomer: Record Customer;
        Currency: Record Currency;
        VatSetup: Record "VAT Posting Setup";
        GeneralLedgerSetup: Record "General Ledger Setup";
        SalesSetup: Record "Sales & Receivables Setup";
        Result: JsonObject;
        Row: JsonObject;
        Items: JsonArray;
        Customers: JsonArray;
        Setups: JsonArray;
        Currencies: JsonArray;
        Rounding: JsonObject;
        Response: Text;
    begin
        GeneralLedgerSetup.Get();
        SalesSetup.Get();
        Rounding := GetCurrencyRounding('', SalesSetup."Invoice Rounding");
        Currency.SetRange(Code, GeneralLedgerSetup."LCY Code");
        if Currency.FindSet() then
            repeat
                Clear(Row);
                Row.Add('code', Currency.Code);
                Row.Add('rounding', GetCurrencyRounding(Currency.Code, SalesSetup."Invoice Rounding"));
                Currencies.Add(Row);
            until Currency.Next() = 0;
        if Item.FindSet() then
            repeat
                Clear(Row);
                Row.Add('number', Item."No.");
                Row.Add('productGroup', Item."VAT Prod. Posting Group");
                Row.Add('taxGroupCode', Item."Tax Group Code");
                Row.Add('lastDirectCost', Item."Last Direct Cost");
                Row.Add('unitPrice', Item."Unit Price");
                Row.Add('baseUnitOfMeasureCode', Item."Base Unit of Measure");
                Row.Add('priceIncludesVat', Item."Price Includes VAT");
                Row.Add('vatBusinessPostingGroupPrice', Item."VAT Bus. Posting Gr. (Price)");
                Row.Add('allowInvoiceDiscount', Item."Allow Invoice Disc.");
                Items.Add(Row);
            until Item.Next() = 0;
        if Customer.FindSet() then
            repeat
                Clear(Row);
                Row.Add('number', Customer."No.");
                Row.Add('businessGroup', Customer."VAT Bus. Posting Group");
                Row.Add('taxAreaCode', Customer."Tax Area Code");
                BillToCustomer := Customer;
                if Customer."Bill-to Customer No." <> '' then
                    BillToCustomer.Get(Customer."Bill-to Customer No.");
                Row.Add('currencyCode', BillToCustomer."Currency Code");
                Customers.Add(Row);
            until Customer.Next() = 0;
        if VatSetup.FindSet() then
            repeat
                Clear(Row);
                Row.Add('businessGroup', VatSetup."VAT Bus. Posting Group");
                Row.Add('productGroup', VatSetup."VAT Prod. Posting Group");
                Row.Add('rate', VatSetup."VAT %");
                Row.Add('vatIdentifier', VatSetup."VAT Identifier");
                // Stable wire values, independent of the BC user's language.
                case VatSetup."VAT Calculation Type" of
                    VatSetup."VAT Calculation Type"::"Normal VAT":
                        Row.Add('calculationType', 'Normal VAT');
                    else
                        Row.Add('calculationType', 'Unsupported');
                end;
                Setups.Add(Row);
            until VatSetup.Next() = 0;
        Result.Add('success', true);
        Result.Add('items', Items);
        Result.Add('customers', Customers);
        Result.Add('setups', Setups);
        Result.Add('rounding', Rounding);
        Result.Add('currencies', Currencies);
        Result.Add('localCurrencyCode', GeneralLedgerSetup."LCY Code");
        Result.WriteTo(Response);
        exit(Response);
    end;

    local procedure GetCurrencyRounding(CurrencyCode: Code[10]; InvoiceEnabled: Boolean): JsonObject
    var
        Currency: Record Currency;
        Rounding: JsonObject;
    begin
        Currency.Initialize(CurrencyCode);
        Rounding.Add('currencyCode', CurrencyCode);
        Rounding.Add('amountPrecision', Currency."Amount Rounding Precision");
        Rounding.Add('unitAmountPrecision', Currency."Unit-Amount Rounding Precision");
        Rounding.Add('invoicePrecision', Currency."Invoice Rounding Precision");
        Rounding.Add('invoiceEnabled', InvoiceEnabled);
        case Currency."VAT Rounding Type" of
            Currency."VAT Rounding Type"::Nearest:
                Rounding.Add('vatDirection', 'Nearest');
            Currency."VAT Rounding Type"::Up:
                Rounding.Add('vatDirection', 'Up');
            Currency."VAT Rounding Type"::Down:
                Rounding.Add('vatDirection', 'Down');
        end;
        case Currency."Invoice Rounding Type" of
            Currency."Invoice Rounding Type"::Nearest:
                Rounding.Add('invoiceDirection', 'Nearest');
            Currency."Invoice Rounding Type"::Up:
                Rounding.Add('invoiceDirection', 'Up');
            Currency."Invoice Rounding Type"::Down:
                Rounding.Add('invoiceDirection', 'Down');
        end;
        exit(Rounding);
    end;

    procedure CalculateLocationInventory(ItemNumber: Code[20]; LocationCode: Code[10]): Decimal
    var
        ItemLedgerEntry: Record "Item Ledger Entry";
    begin
        ItemLedgerEntry.SetRange("Item No.", ItemNumber);
        ItemLedgerEntry.SetRange("Location Code", LocationCode);
        ItemLedgerEntry.SetRange(Open, true);
        ItemLedgerEntry.CalcSums("Remaining Quantity");

        exit(ItemLedgerEntry."Remaining Quantity");
    end;
}
