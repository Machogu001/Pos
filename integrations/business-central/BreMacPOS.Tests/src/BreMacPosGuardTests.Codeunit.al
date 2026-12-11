codeunit 50610 "BreMac POS Guard Tests"
{
    Subtype = Test;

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
