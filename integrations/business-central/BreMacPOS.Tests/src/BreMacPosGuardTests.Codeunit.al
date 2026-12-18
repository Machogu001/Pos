codeunit 50610 "BreMac POS Guard Tests"
{
    Subtype = Test;
    EventSubscriberInstance = Manual;

    var
        RejectedPriceItem: Code[20];
        GenericValidationError: Boolean;
        StopTestLineModification: Boolean;
        ChangeTestLineBaseQuantity: Boolean;

    [Test]
    [TransactionModel(TransactionModel::AutoCommit)]
    procedure PriceValidationRollsBackDraftAndReturnsTheItemWithoutAHold()
    begin
        AssertValidationRollsBack(false, 'price_below_cost');
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoCommit)]
    procedure OtherLineValidationRollsBackDraftAndReturnsTheItemWithoutAHold()
    begin
        AssertValidationRollsBack(true, 'sale_validation_failed');
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoCommit)]
    procedure GuardedSaleRejectsMismatchedBaseQuantity()
    begin
        AssertQuantityGuardRejects(true);
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoCommit)]
    procedure UnguardedSaleRejectsPricingQuantityFields()
    begin
        AssertQuantityGuardRejects(false);
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoRollback)]
    procedure PromotionConfigurationReturnsBonusAndGiftCollections()
    var
        Integration: Codeunit "BreMac POS Sales Integration";
        Result: JsonObject;
        Value: JsonToken;
    begin
        if not Result.ReadFrom(Integration.GetPromotionConfiguration()) then
            Error('Promotion configuration did not return valid JSON.');
        if not Result.Get('bonusRules', Value) or not Value.IsArray() then
            Error('Promotion configuration did not return bonus rules as an array.');
        if not Result.Get('giftRules', Value) or not Value.IsArray() then
            Error('Promotion configuration did not return gift rules as an array.');
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoRollback)]
    procedure PromotionConfigurationMarksUnsupportedGiftTables()
    var
        Integration: Codeunit "BreMac POS Sales Integration";
        Result: JsonObject;
        Value: JsonToken;
        GiftRules: JsonArray;
    begin
        if not Result.ReadFrom(Integration.GetPromotionConfiguration()) or
           not Result.Get('giftRules', Value) or not Value.IsArray()
        then
            Error('Promotion configuration did not return gift rules as an array.');
        GiftRules := Value.AsArray();
        AssertGiftMarker(GiftRules, 'itemGift', GiftTableHasRows('Gift Setup', false));
        AssertGiftMarker(GiftRules, 'datedCashGift', GiftTableHasRows('Cash Sale Gift Item', true));
        AssertItemGiftMarkers(GiftRules);
    end;

    local procedure AssertItemGiftMarkers(GiftRules: JsonArray)
    var
        AllObjWithCaption: Record AllObjWithCaption;
        GiftTable: RecordRef;
        Entry: JsonToken;
        Value: JsonToken;
        Rule: JsonObject;
        ItemCode: Text;
        Found: Boolean;
    begin
        AllObjWithCaption.SetRange("Object Type", AllObjWithCaption."Object Type"::Table);
        AllObjWithCaption.SetRange("Object Name", 'Gift Setup');
        if not AllObjWithCaption.FindFirst() then
            exit;
        GiftTable.Open(AllObjWithCaption."Object ID");
        if GiftTable.FindSet() then
            repeat
                ItemCode := GiftTable.Field(1).Value;
                Found := false;
                foreach Entry in GiftRules do
                    if Entry.IsObject() then begin
                        Rule := Entry.AsObject();
                        if Rule.Get('unsupportedType', Value) then
                            if Value.IsValue() then
                                if Value.AsValue().AsText() = 'itemGift' then
                                    if Rule.Get('itemNumber', Value) then
                                        if Value.IsValue() then
                                            if Value.AsValue().AsText() = ItemCode then
                                                Found := true;
                    end;
                if not Found then
                    Error('Promotion configuration did not identify a gift setup item.');
            until GiftTable.Next() = 0;
        GiftTable.Close();
    end;

    local procedure GiftTableHasRows(TableName: Text; RequireDated: Boolean): Boolean
    var
        AllObjWithCaption: Record AllObjWithCaption;
        GiftTable: RecordRef;
        HasRows: Boolean;
    begin
        AllObjWithCaption.SetRange("Object Type", AllObjWithCaption."Object Type"::Table);
        AllObjWithCaption.SetRange("Object Name", TableName);
        if not AllObjWithCaption.FindFirst() then
            exit(false);
        GiftTable.Open(AllObjWithCaption."Object ID");
        HasRows := not GiftTable.IsEmpty();
        if RequireDated then
            HasRows := HasRows and (GiftTable.Field(1).Name = 'Lower Sale Limit (LCY)');
        GiftTable.Close();
        exit(HasRows);
    end;

    local procedure AssertGiftMarker(GiftRules: JsonArray; Marker: Text; Expected: Boolean)
    var
        Entry: JsonToken;
        Value: JsonToken;
        Rule: JsonObject;
        Found: Boolean;
    begin
        foreach Entry in GiftRules do
            if Entry.IsObject() then begin
                Rule := Entry.AsObject();
                if Rule.Get('unsupportedType', Value) then
                    if Value.IsValue() then
                        if Value.AsValue().AsText() = Marker then
                            Found := true;
            end;
        if Found <> Expected then
            Error('Unexpected unsupported gift marker %1.', Marker);
    end;

    [Test]
    [TransactionModel(TransactionModel::AutoRollback)]
    procedure GuardedPreparationRejectsQuantityChangedDuringSave()
    var
        InvoiceLine: Record "Sales Invoice Line";
        Invoice: Record "Sales Invoice Header";
        Customer: Record Customer;
        ItemUnit: Record "Item Unit of Measure";
        DateCheck: Codeunit "Gen. Jnl.-Check Line";
        Subscriber: Codeunit "BreMac POS Guard Tests";
        Integration: Codeunit "BreMac POS Sales Integration";
        Payload: JsonObject;
        Line: JsonObject;
        Lines: JsonArray;
        DraftNo: Code[20];
        SaleJson: Text;
    begin
        InvoiceLine.SetRange(Type, InvoiceLine.Type::Item);
        InvoiceLine.SetFilter("No.", '<>%1', '');
        InvoiceLine.SetFilter("Unit of Measure Code", '<>%1', '');
        InvoiceLine.SetFilter("Location Code", '<>%1', '');
        InvoiceLine.SetFilter("Shortcut Dimension 1 Code", '<>%1', '');
        if not InvoiceLine.FindFirst() then
            Error('This sandbox test requires a posted item invoice with a unit, location and branch dimension.');
        Invoice.Get(InvoiceLine."Document No.");
        Invoice.TestField("Salesperson Code");
        Customer.Get(Invoice."Sell-to Customer No.");
        Customer.TestField("Global Dimension 1 Code");
        ItemUnit.Get(InvoiceLine."No.", InvoiceLine."Unit of Measure Code");
        ItemUnit.TestField("Qty. per Unit of Measure");
        if DateCheck.DateNotAllowed(WorkDate()) then
            Error('The sandbox test work date must be an allowed posting date.');

        Line.Add('lineObjectNumber', InvoiceLine."No.");
        Line.Add('unitOfMeasureCode', InvoiceLine."Unit of Measure Code");
        Line.Add('quantity', 1);
        Line.Add('unitPrice', InvoiceLine."Unit Price");
        Line.Add('expectedQtyPerUnit', ItemUnit."Qty. per Unit of Measure");
        Line.Add('expectedBaseQuantity', ItemUnit."Qty. per Unit of Measure");
        Lines.Add(Line);
        Payload.Add('externalDocumentNumber', UniqueValue());
        Payload.Add('customerNumber', Customer."No.");
        Payload.Add('salespersonCode', Invoice."Salesperson Code");
        Payload.Add('locationCode', InvoiceLine."Location Code");
        Payload.Add('postingDate', Format(WorkDate(), 0, 9));
        Payload.Add('usePosLocation', true);
        Payload.Add('lines', Lines);
        Payload.WriteTo(SaleJson);

        Subscriber.SetChangeTestLineBaseQuantity(true);
        BindSubscription(Subscriber);
        asserterror Integration.PrepareGuardedSale(SaleJson, DraftNo);
        if StrPos(GetLastErrorText(), 'differs from the POS physical quantity') = 0 then
            Error('Unexpected quantity validation error: %1', GetLastErrorText());
        UnbindSubscription(Subscriber);
    end;

    local procedure AssertQuantityGuardRejects(Guarded: Boolean)
    var
        InvoiceLine: Record "Sales Invoice Line";
        Invoice: Record "Sales Invoice Header";
        Customer: Record Customer;
        ItemUnit: Record "Item Unit of Measure";
        Guard: Record "BreMac POS Sale Guard";
        Draft: Record "Sales Header";
        DateCheck: Codeunit "Gen. Jnl.-Check Line";
        Subscriber: Codeunit "BreMac POS Guard Tests";
        Integration: Codeunit "BreMac POS Sales Integration";
        Payload: JsonObject;
        Line: JsonObject;
        Lines: JsonArray;
        Result: JsonObject;
        Token: JsonToken;
        PostingKey: Code[50];
        ExternalNumber: Code[35];
        SaleJson: Text;
        ErrorText: Text;
    begin
        InvoiceLine.SetRange(Type, InvoiceLine.Type::Item);
        InvoiceLine.SetFilter("No.", '<>%1', '');
        InvoiceLine.SetFilter("Unit of Measure Code", '<>%1', '');
        InvoiceLine.SetFilter("Location Code", '<>%1', '');
        InvoiceLine.SetFilter("Shortcut Dimension 1 Code", '<>%1', '');
        if not InvoiceLine.FindFirst() then
            Error('This sandbox test requires a posted item invoice with a unit, location and branch dimension.');
        Invoice.Get(InvoiceLine."Document No.");
        Invoice.TestField("Salesperson Code");
        Customer.Get(Invoice."Sell-to Customer No.");
        Customer.TestField("Global Dimension 1 Code");
        ItemUnit.Get(InvoiceLine."No.", InvoiceLine."Unit of Measure Code");
        ItemUnit.TestField("Qty. per Unit of Measure");
        if DateCheck.DateNotAllowed(WorkDate()) then
            Error('The sandbox test work date must be an allowed posting date.');

        PostingKey := UniqueValue();
        ExternalNumber := UniqueValue();
        Line.Add('lineObjectNumber', InvoiceLine."No.");
        Line.Add('unitOfMeasureCode', InvoiceLine."Unit of Measure Code");
        Line.Add('quantity', 1);
        Line.Add('unitPrice', InvoiceLine."Unit Price");
        Line.Add('expectedQtyPerUnit', ItemUnit."Qty. per Unit of Measure");
        Line.Add('expectedBaseQuantity', ItemUnit."Qty. per Unit of Measure" + 1);
        Lines.Add(Line);
        Payload.Add('postingKey', PostingKey);
        Payload.Add('externalDocumentNumber', ExternalNumber);
        Payload.Add('customerNumber', Customer."No.");
        Payload.Add('salespersonCode', Invoice."Salesperson Code");
        Payload.Add('locationCode', InvoiceLine."Location Code");
        Payload.Add('postingDate', Format(WorkDate(), 0, 9));
        Payload.Add('usePosLocation', true);
        Payload.Add('lines', Lines);
        Payload.WriteTo(SaleJson);

        Subscriber.SetStopTestLineModification(true);
        BindSubscription(Subscriber);
        Commit();
        if Guarded then begin
            Result.ReadFrom(Integration.PostSaleV8(SaleJson));
            if not Result.Get('rejectedBeforePosting', Token) then
                Error('The mismatched quantity must be rejected before posting.');
            if not Token.AsValue().AsBoolean() then
                Error('The mismatched quantity must be rejected before posting.');
            Result.Get('message', Token);
            ErrorText := Token.AsValue().AsText();
            if StrPos(ErrorText, 'differs from the POS physical quantity') = 0 then
                Error('Unexpected quantity validation error: %1', ErrorText);
        end else begin
            asserterror Integration.PostSaleV5(SaleJson);
            ErrorText := GetLastErrorText();
            if StrPos(ErrorText, 'require guarded posting') = 0 then
                Error('Unexpected unguarded posting error: %1', ErrorText);
        end;
        UnbindSubscription(Subscriber);
        if Guard.Get(PostingKey) then
            Error('A rejected quantity must not leave a posting guard.');
        Draft.SetRange("External Document No.", ExternalNumber);
        if not Draft.IsEmpty() then
            Error('A rejected quantity must not leave a draft.');
        Invoice.SetRange("External Document No.", ExternalNumber);
        if not Invoice.IsEmpty() then
            Error('A rejected quantity must never post an invoice.');
    end;

    procedure SetStopTestLineModification(Value: Boolean)
    begin
        StopTestLineModification := Value;
    end;

    procedure SetChangeTestLineBaseQuantity(Value: Boolean)
    begin
        ChangeTestLineBaseQuantity := Value;
    end;

    [EventSubscriber(ObjectType::Table, Database::"Sales Line", 'OnBeforeModifyEvent', '', false, false)]
    local procedure StopTestSaleBeforePosting(var Rec: Record "Sales Line"; var xRec: Record "Sales Line"; RunTrigger: Boolean)
    begin
        if StopTestLineModification then
            Error('Sandbox safety stop: the test sale cannot be posted.');
        if ChangeTestLineBaseQuantity and RunTrigger then
            Rec."Quantity (Base)" += 1;
    end;

    local procedure AssertValidationRollsBack(GenericError: Boolean; ExpectedErrorCode: Text)
    var
        InvoiceLine: Record "Sales Invoice Line";
        Invoice: Record "Sales Invoice Header";
        Customer: Record Customer;
        Guard: Record "BreMac POS Sale Guard";
        Draft: Record "Sales Header";
        Subscriber: Codeunit "BreMac POS Guard Tests";
        Integration: Codeunit "BreMac POS Sales Integration";
        DateCheck: Codeunit "Gen. Jnl.-Check Line";
        Payload: JsonObject;
        Line: JsonObject;
        Lines: JsonArray;
        Result: JsonObject;
        Token: JsonToken;
        PostingKey: Code[50];
        ExternalNumber: Code[35];
        SaleJson: Text;
    begin
        InvoiceLine.SetRange(Type, InvoiceLine.Type::Item);
        InvoiceLine.SetFilter("No.", '<>%1', '');
        InvoiceLine.SetFilter("Location Code", '<>%1', '');
        InvoiceLine.SetFilter("Shortcut Dimension 1 Code", '<>%1', '');
        if not InvoiceLine.FindFirst() then
            Error('This sandbox test requires a posted item invoice with a location and branch dimension.');
        Invoice.Get(InvoiceLine."Document No.");
        Invoice.TestField("Salesperson Code");
        Customer.Get(Invoice."Sell-to Customer No.");
        Customer.TestField("Global Dimension 1 Code");
        if DateCheck.DateNotAllowed(WorkDate()) then
            Error('The sandbox test work date must be an allowed posting date.');
        PostingKey := UniqueValue();
        ExternalNumber := UniqueValue();
        Line.Add('lineObjectNumber', InvoiceLine."No.");
        Line.Add('unitOfMeasureCode', InvoiceLine."Unit of Measure Code");
        Line.Add('quantity', 1);
        Line.Add('unitPrice', InvoiceLine."Unit Price");
        Lines.Add(Line);
        Payload.Add('postingKey', PostingKey);
        Payload.Add('externalDocumentNumber', ExternalNumber);
        Payload.Add('customerNumber', Customer."No.");
        Payload.Add('salespersonCode', Invoice."Salesperson Code");
        Payload.Add('locationCode', InvoiceLine."Location Code");
        Payload.Add('postingDate', Format(WorkDate(), 0, 9));
        Payload.Add('usePosLocation', true);
        Payload.Add('lines', Lines);
        Payload.WriteTo(SaleJson);
        Subscriber.SetRejectedPriceItem(InvoiceLine."No.");
        Subscriber.SetGenericValidationError(GenericError);
        BindSubscription(Subscriber);
        Commit();
        Result.ReadFrom(Integration.PostSaleV7(SaleJson));
        UnbindSubscription(Subscriber);
        Result.Get('rejectedBeforePosting', Token);
        if not Token.AsValue().AsBoolean() then
            Error('The price error was not confirmed before posting.');
        Result.Get('itemNumber', Token);
        if Token.AsValue().AsText() <> InvoiceLine."No." then
            Error('The price error returned the wrong item.');
        Result.Get('errorCode', Token);
        if Token.AsValue().AsText() <> ExpectedErrorCode then
            Error('The price error returned the wrong rejection code.');
        if Guard.Get(PostingKey) then
            Error('The rejected price must not leave a posting guard.');
        Draft.SetRange("External Document No.", ExternalNumber);
        if not Draft.IsEmpty() then
            Error('Price validation must roll back the draft.');
        Invoice.SetRange("External Document No.", ExternalNumber);
        if not Invoice.IsEmpty() then
            Error('Price validation must never post an invoice.');
    end;

    procedure SetRejectedPriceItem(ItemNumber: Code[20])
    begin
        RejectedPriceItem := ItemNumber;
    end;

    procedure SetGenericValidationError(Value: Boolean)
    begin
        GenericValidationError := Value;
    end;

    [EventSubscriber(ObjectType::Table, Database::"Sales Line", 'OnBeforeValidateEvent', 'Unit Price', false, false)]
    local procedure RejectTestPrice(var Rec: Record "Sales Line"; var xRec: Record "Sales Line"; CurrFieldNo: Integer)
    begin
        if (RejectedPriceItem <> '') and (Rec."No." = RejectedPriceItem) then begin
            if GenericValidationError then
                Error('The selected item is blocked by a test sales validation.');
            Error('You cannot sell below the unit cost. The Last Buying Price is 19.1361.');
        end;
    end;

    [Test]
    procedure DifferentPostingKeysMayShareExternalNumber()
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        Invoice: Record "Sales Invoice Header";
        Integration: Codeunit "BreMac POS Sales Integration";
        ExternalNumber: Code[35];
        NewKey: Code[50];
        SaleJson: Text;
    begin
        ExternalNumber := UniqueValue();
        LegacyGuard.Init();
        LegacyGuard."Posting Key" := UniqueValue();
        LegacyGuard."External Document No." := ExternalNumber;
        LegacyGuard."Customer No." := 'TEST';
        LegacyGuard.Insert();

        Guard.Init();
        Guard."Posting Key" := UniqueValue();
        Guard."External Document No." := ExternalNumber;
        Guard."Customer No." := 'TEST';
        Guard.Insert();

        Invoice.Init();
        Invoice."No." := CopyStr(UniqueValue(), 1, MaxStrLen(Invoice."No."));
        Invoice."External Document No." := ExternalNumber;
        Invoice."Sell-to Customer No." := 'TEST';
        Invoice.Insert();

        NewKey := UniqueValue();
        SaleJson := MakeSaleJson(NewKey, ExternalNumber);
        asserterror Integration.PostSaleV7(SaleJson);
        if StrPos(GetLastErrorText(), 'must be an ISO date') = 0 then
            Error('A different posting key was blocked before date validation: %1', GetLastErrorText());
        if Guard.Get(NewKey) then
            Error('An invalid date must not create a guard.');
    end;

    [Test]
    procedure ExistingLegacyAndNewKeysRemainProtected()
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        Integration: Codeunit "BreMac POS Sales Integration";
        CryptographyManagement: Codeunit "Cryptography Management";
        HashAlgorithm: Option MD5,SHA1,SHA256,SHA384,SHA512;
        ExternalNumber: Code[35];
        SaleJson: Text;
    begin
        ExternalNumber := UniqueValue();
        LegacyGuard.Init();
        LegacyGuard."Posting Key" := UniqueValue();
        LegacyGuard."External Document No." := ExternalNumber;
        LegacyGuard."Customer No." := 'TEST';
        SaleJson := MakeSaleJson(LegacyGuard."Posting Key", ExternalNumber);
        LegacyGuard."Payload Hash" := CryptographyManagement.GenerateHash(SaleJson, HashAlgorithm::SHA256);
        LegacyGuard.Insert();
        AssertGuardFound(Integration, LegacyGuard."Posting Key");
        asserterror Integration.PostSaleV7(SaleJson);
        if StrPos(GetLastErrorText(), 'already being posted') = 0 then
            Error('The legacy pending key was not protected: %1', GetLastErrorText());

        Guard.Init();
        Guard."Posting Key" := UniqueValue();
        Guard."External Document No." := ExternalNumber;
        Guard."Customer No." := 'TEST';
        SaleJson := MakeSaleJson(Guard."Posting Key", ExternalNumber);
        Guard."Payload Hash" := CryptographyManagement.GenerateHash(SaleJson, HashAlgorithm::SHA256);
        Guard.Insert();
        AssertGuardFound(Integration, Guard."Posting Key");
        asserterror Integration.PostSaleV7(SaleJson);
        if StrPos(GetLastErrorText(), 'already being posted') = 0 then
            Error('The new pending key was not protected: %1', GetLastErrorText());
    end;

    [Test]
    procedure CompletedLegacyKeyReturnsItsPostedInvoice()
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Invoice: Record "Sales Invoice Header";
        Integration: Codeunit "BreMac POS Sales Integration";
        CryptographyManagement: Codeunit "Cryptography Management";
        HashAlgorithm: Option MD5,SHA1,SHA256,SHA384,SHA512;
        Result: JsonObject;
        NumberToken: JsonToken;
        SaleJson: Text;
    begin
        Invoice.Init();
        Invoice."No." := CopyStr(UniqueValue(), 1, MaxStrLen(Invoice."No."));
        Invoice.Insert();

        LegacyGuard.Init();
        LegacyGuard."Posting Key" := UniqueValue();
        LegacyGuard."External Document No." := UniqueValue();
        LegacyGuard."Customer No." := 'TEST';
        LegacyGuard.Completed := true;
        LegacyGuard."Posted Invoice No." := Invoice."No.";
        SaleJson := MakeSaleJson(LegacyGuard."Posting Key", LegacyGuard."External Document No.");
        LegacyGuard."Payload Hash" := CryptographyManagement.GenerateHash(SaleJson, HashAlgorithm::SHA256);
        LegacyGuard.Insert();

        Result.ReadFrom(Integration.PostSaleV7(SaleJson));
        if not Result.Get('number', NumberToken) then
            Error('The existing posted invoice number was not returned.');
        if NumberToken.AsValue().AsText() <> Invoice."No." then
            Error('The wrong posted invoice was returned for the existing key.');
    end;

    [Test]
    procedure ReleaseOnlyRemovesIncompleteGuardsWithoutPostedDocuments()
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        Invoice: Record "Sales Invoice Header";
        Integration: Codeunit "BreMac POS Sales Integration";
        ExternalNumber: Code[35];
        LegacyKey: Code[50];
    begin
        ExternalNumber := UniqueValue();
        LegacyKey := UniqueValue();
        LegacyGuard.Init();
        LegacyGuard."Posting Key" := LegacyKey;
        LegacyGuard."External Document No." := ExternalNumber;
        LegacyGuard.Insert();
        Integration.ReleaseUnpostedSale(LegacyKey);
        if LegacyGuard.Get(LegacyKey) then
            Error('The unposted legacy guard was not released.');

        Guard.Init();
        Guard."Posting Key" := UniqueValue();
        Guard."External Document No." := ExternalNumber;
        Guard.Insert();
        Invoice.Init();
        Invoice."No." := CopyStr(UniqueValue(), 1, MaxStrLen(Invoice."No."));
        Invoice."External Document No." := ExternalNumber;
        Invoice.Insert();
        asserterror Integration.ReleaseUnpostedSale(Guard."Posting Key");
        if not Guard.Get(Guard."Posting Key") then
            Error('A guard with a posted invoice must remain.');
    end;

    [Test]
    procedure CompletedGuardCannotBeReleased()
    var
        Guard: Record "BreMac POS Sale Guard";
        Integration: Codeunit "BreMac POS Sales Integration";
        PostingKey: Code[50];
    begin
        PostingKey := UniqueValue();
        Guard.Init();
        Guard."Posting Key" := PostingKey;
        Guard."External Document No." := UniqueValue();
        Guard.Completed := true;
        Guard.Insert();
        asserterror Integration.ReleaseUnpostedSale(PostingKey);
        if not Guard.Get(PostingKey) then
            Error('A completed guard must remain.');
    end;

    local procedure MakeSaleJson(PostingKey: Code[50]; ExternalNumber: Code[35]): Text
    var
        Payload: JsonObject;
        Result: Text;
    begin
        Payload.Add('postingKey', PostingKey);
        Payload.Add('externalDocumentNumber', ExternalNumber);
        Payload.Add('customerNumber', 'TEST');
        Payload.Add('postingDate', 'not-a-date');
        Payload.WriteTo(Result);
        exit(Result);
    end;

    local procedure AssertGuardFound(Integration: Codeunit "BreMac POS Sales Integration"; PostingKey: Code[50])
    var
        Result: JsonObject;
        FoundToken: JsonToken;
    begin
        Result.ReadFrom(Integration.GetSaleGuardStatus(PostingKey));
        if not Result.Get('found', FoundToken) then
            Error('The guard status did not include a found flag.');
        if not FoundToken.AsValue().AsBoolean() then
            Error('The existing guard was not found.');
    end;

    local procedure UniqueValue(): Code[35]
    begin
        exit(CopyStr(DelChr(Format(CreateGuid()), '=', '{}-'), 1, 35));
    end;
}
