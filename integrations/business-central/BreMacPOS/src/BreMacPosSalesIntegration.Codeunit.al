codeunit 50603 "BreMac POS Sales Integration"
{
    Permissions = tabledata Customer = R,
        tabledata "BreMac POS Post Guard" = RIMD,
        tabledata "BreMac POS Sale Guard" = RIMD,
        tabledata "Custom Report Selection" = R,
        tabledata "Default Dimension" = R,
        tabledata "Cust. Ledger Entry" = RM,
        tabledata "General Ledger Setup" = R,
        tabledata Currency = R,
        tabledata Item = R,
        tabledata "Item Ledger Entry" = R,
        tabledata "Item Unit of Measure" = R,
        tabledata Location = R,
        tabledata "No. Series" = R,
        tabledata "No. Series Line" = RM,
        tabledata "Report Selections" = R,
        tabledata "Reservation Entry" = RIMD,
        tabledata "Sales Header" = RIMD,
        tabledata "Sales Line" = RIMD,
        tabledata "Sales Invoice Header" = RM,
        tabledata "Sales Shipment Header" = R,
        tabledata "Salesperson/Purchaser" = R;

    var
        PriceValidationItemNumber: Code[20];
        PriceValidationItemDescription: Text;

    procedure PostSaleV7(SaleJson: Text): Text
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        ExistingGuard: Record "BreMac POS Sale Guard" temporary;
        Invoice: Record "Sales Invoice Header";
        CryptographyManagement: Codeunit "Cryptography Management";
        GenJnlCheckLine: Codeunit "Gen. Jnl.-Check Line";
        Preparation: Codeunit "BreMac POS Sale Preparation";
        SalesHeader: Record "Sales Header";
        Payload: JsonObject;
        Response: JsonObject;
        HashAlgorithm: Option MD5,SHA1,SHA256,SHA384,SHA512;
        PostingKeyText: Text;
        ExternalNumberText: Text;
        CustomerNumberText: Text;
        PostingKey: Code[50];
        ExternalNumber: Code[35];
        CustomerNumber: Code[20];
        PayloadHash: Text[64];
        DraftNo: Code[20];
        ResponseJson: Text;
        PreparationError: Text;
        PriceItemNumber: Code[20];
        PriceItemDescription: Text;
    begin
        Payload.ReadFrom(SaleJson);
        PostingKeyText := GetRequiredText(Payload, 'postingKey');
        ExternalNumberText := GetRequiredText(Payload, 'externalDocumentNumber');
        CustomerNumberText := GetRequiredText(Payload, 'customerNumber');
        if (StrLen(PostingKeyText) > MaxStrLen(Guard."Posting Key")) or
           (StrLen(ExternalNumberText) > MaxStrLen(Guard."External Document No.")) or
           (StrLen(CustomerNumberText) > MaxStrLen(Guard."Customer No."))
        then
            Error('The POS posting key, external document number or customer number is too long.');

        PostingKey := PostingKeyText;
        ExternalNumber := ExternalNumberText;
        CustomerNumber := CustomerNumberText;
        PayloadHash := CryptographyManagement.GenerateHash(SaleJson, HashAlgorithm::SHA256);
        LegacyGuard.LockTable();
        Guard.LockTable();
        if FindSaleGuard(PostingKey, LegacyGuard, Guard, ExistingGuard) then begin
            if (ExistingGuard."External Document No." <> ExternalNumber) or
               (ExistingGuard."Customer No." <> CustomerNumber) or
               (ExistingGuard."Payload Hash" <> PayloadHash)
            then
                Error('The POS posting key is already associated with a different sale.');
            if not ExistingGuard.Completed then
                Error('This POS sale is already being posted or requires reconciliation in Business Central.');
            if not Invoice.Get(ExistingGuard."Posted Invoice No.") then
                Error('The posted invoice for this POS sale could not be found. Reconcile it before retrying.');
            exit(PostedInvoiceResponse(Invoice));
        end;

        if GenJnlCheckLine.DateNotAllowed(GetRequiredDate(Payload, 'postingDate')) then begin
            Response.Add('success', true);
            Response.Add('rejectedBeforePosting', true);
            Response.Add('postingKey', PostingKey);
            Response.Add('errorCode', 'posting_date_not_allowed');
            Response.Add('message', 'Posting Date is not within your range of allowed posting dates.');
            Response.WriteTo(ResponseJson);
            exit(ResponseJson);
        end;

        Guard.Init();
        Guard."Posting Key" := PostingKey;
        Guard."External Document No." := ExternalNumber;
        Guard."Customer No." := CustomerNumber;
        Guard."Payload Hash" := PayloadHash;
        Guard.Insert(true);
        Commit();

        Preparation.SetSale(SaleJson);
        if not Preparation.Run() then begin
            PreparationError := GetLastErrorText();
            Preparation.GetPriceItem(PriceItemNumber, PriceItemDescription);
            Guard.LockTable();
            Guard.Get(PostingKey);
            Guard.TestField(Completed, false);
            Guard.TestField("Payload Hash", PayloadHash);
            Guard.Delete(true);
            Response.Add('success', true);
            Response.Add('rejectedBeforePosting', true);
            Response.Add('postingKey', PostingKey);
            if (PriceItemNumber <> '') and
               (StrPos(LowerCase(PreparationError), 'you cannot sell below the unit cost.') = 1)
            then
                Response.Add('errorCode', 'price_below_cost')
            else
                Response.Add('errorCode', 'sale_validation_failed');
            if PriceItemNumber <> '' then begin
                Response.Add('itemNumber', PriceItemNumber);
                Response.Add('itemDescription', PriceItemDescription);
            end;
            Response.Add('message', PreparationError);
            Response.WriteTo(ResponseJson);
            exit(ResponseJson);
        end;
        DraftNo := Preparation.GetDraftNo();
        SalesHeader.Get(SalesHeader."Document Type"::Order, DraftNo);
        PostPreparedSale(SalesHeader, DraftNo, ResponseJson, GetOptionalBoolean(Payload, 'allocateItemTracking'), true);
        Response.ReadFrom(ResponseJson);
        FindPostedInvoiceById(GetRequiredText(Response, 'id'), Invoice);
        Invoice.TestField("External Document No.", ExternalNumber);
        Invoice.TestField("Sell-to Customer No.", CustomerNumber);
        Guard.Get(PostingKey);
        Guard.Completed := true;
        Guard."Posted Invoice No." := Invoice."No.";
        Guard.Modify(true);
        Commit();
        exit(ResponseJson);
    end;

    procedure PostSaleV8(SaleJson: Text): Text
    begin
        exit(PostSaleV7(SaleJson));
    end;

    procedure VerifyPostedSale(SaleJson: Text): Text
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        ExistingGuard: Record "BreMac POS Sale Guard" temporary;
        Invoice: Record "Sales Invoice Header";
        CryptographyManagement: Codeunit "Cryptography Management";
        Payload: JsonObject;
        HashAlgorithm: Option MD5,SHA1,SHA256,SHA384,SHA512;
        PostingKey: Text;
    begin
        Payload.ReadFrom(SaleJson);
        PostingKey := GetRequiredText(Payload, 'postingKey');
        if (StrLen(PostingKey) > MaxStrLen(Guard."Posting Key")) or
           not FindSaleGuard(PostingKey, LegacyGuard, Guard, ExistingGuard)
        then
            Error('The POS posting guard was not found. Reconciliation is required.');
        if not ExistingGuard.Completed then
            Error('This POS sale is still pending or requires reconciliation.');
        if ExistingGuard."Payload Hash" <> CryptographyManagement.GenerateHash(SaleJson, HashAlgorithm::SHA256) then
            Error('The POS sale no longer matches the original posting request. Reconciliation is required.');
        if not Invoice.Get(ExistingGuard."Posted Invoice No.") then
            Error('The posted invoice for this POS sale could not be found. Reconcile it before retrying.');
        Invoice.TestField("External Document No.", ExistingGuard."External Document No.");
        Invoice.TestField("Sell-to Customer No.", ExistingGuard."Customer No.");
        exit(PostedInvoiceResponse(Invoice));
    end;

    procedure GetSaleGuardStatus(PostingKeyText: Text): Text
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        ExistingGuard: Record "BreMac POS Sale Guard" temporary;
        Result: JsonObject;
        Response: Text;
        Found: Boolean;
    begin
        if (PostingKeyText = '') or (StrLen(PostingKeyText) > MaxStrLen(Guard."Posting Key")) then
            Error('The POS posting key is missing or too long.');
        Found := FindSaleGuard(PostingKeyText, LegacyGuard, Guard, ExistingGuard);
        Result.Add('success', true);
        Result.Add('found', Found);
        if Found then begin
            Result.Add('externalDocumentNumber', ExistingGuard."External Document No.");
            Result.Add('customerNumber', ExistingGuard."Customer No.");
            Result.Add('completed', ExistingGuard.Completed);
            Result.Add('postedInvoiceNumber', ExistingGuard."Posted Invoice No.");
        end;
        Result.WriteTo(Response);
        exit(Response);
    end;

    procedure ReleaseUnpostedSale(PostingKeyText: Text): Text
    var
        LegacyGuard: Record "BreMac POS Post Guard";
        Guard: Record "BreMac POS Sale Guard";
        ExistingGuard: Record "BreMac POS Sale Guard" temporary;
        Invoice: Record "Sales Invoice Header";
        Shipment: Record "Sales Shipment Header";
        Result: JsonObject;
        Response: Text;
        PostingKey: Code[50];
        Found: Boolean;
    begin
        if (PostingKeyText = '') or (StrLen(PostingKeyText) > MaxStrLen(Guard."Posting Key")) then
            Error('The POS posting key is missing or too long.');
        PostingKey := PostingKeyText;
        LegacyGuard.LockTable();
        Guard.LockTable();
        Found := FindSaleGuard(PostingKey, LegacyGuard, Guard, ExistingGuard);
        if Found then begin
            if ExistingGuard.Completed then
                Error('This POS sale has a completed posting guard and cannot be released.');
            ExistingGuard.TestField("External Document No.");
            Invoice.SetRange("External Document No.", ExistingGuard."External Document No.");
            if not Invoice.IsEmpty() then
                Error('A posted invoice has this external document number. Reconcile it before releasing the sale.');
            Shipment.SetRange("External Document No.", ExistingGuard."External Document No.");
            if not Shipment.IsEmpty() then
                Error('A posted shipment has this external document number. Reconcile it before releasing the sale.');
            if LegacyGuard.Get(PostingKey) then
                LegacyGuard.Delete(true)
            else
                Guard.Delete(true);
        end;
        Result.Add('success', true);
        Result.Add('postingKey', PostingKey);
        Result.Add('released', Found);
        Result.WriteTo(Response);
        exit(Response);
    end;

    local procedure FindSaleGuard(PostingKey: Code[50]; var LegacyGuard: Record "BreMac POS Post Guard"; var Guard: Record "BreMac POS Sale Guard"; var ExistingGuard: Record "BreMac POS Sale Guard" temporary): Boolean
    begin
        ExistingGuard.Init();
        if LegacyGuard.Get(PostingKey) then begin
            ExistingGuard.TransferFields(LegacyGuard);
            exit(true);
        end;
        if Guard.Get(PostingKey) then begin
            ExistingGuard.TransferFields(Guard);
            exit(true);
        end;
        exit(false);
    end;

    procedure GetVatConfiguration(): Text
    var
        Integration: Codeunit "BreMac POS Integration";
    begin
        exit(Integration.GetVatConfiguration());
    end;

    procedure GetPricingCapabilities(): Text
    var
        Company: Record Company;
        PriceCalculationMgt: Codeunit "Price Calculation Mgt.";
        Response: JsonObject;
        ResponseText: Text;
    begin
        Company.Get(CompanyName());
        Response.Add('success', true);
        Response.Add('companyId', Company.Id);
        Response.Add('extendedPriceCalculation', PriceCalculationMgt.IsExtendedPriceCalculationEnabled());
        Response.WriteTo(ResponseText);
        exit(ResponseText);
    end;

    procedure GetPromotionConfiguration(): Text
    var
        Integration: Codeunit "BreMac POS Integration";
    begin
        exit(Integration.GetPromotionConfiguration());
    end;

    procedure GetPromotionTableCandidates(): Text
    var
        Integration: Codeunit "BreMac POS Integration";
    begin
        exit(Integration.GetPromotionTableCandidates());
    end;

    procedure GetPromotionTableFields(TableId: Integer): Text
    var
        Integration: Codeunit "BreMac POS Integration";
    begin
        exit(Integration.GetPromotionTableFields(TableId));
    end;

    procedure PostSaleV6(SaleJson: Text): Text
    var
        Payload: JsonObject;
        DraftNo: Code[20];
        ResponseJson: Text;
    begin
        Payload.ReadFrom(SaleJson);
        if not GetOptionalBoolean(Payload, 'validateVat') then
            Error('VAT-validated posting requires the POS VAT configuration.');
        ExecutePostSale(SaleJson, DraftNo, ResponseJson, GetOptionalBoolean(Payload, 'usePosLocation'), false);
        exit(ResponseJson);
    end;

    procedure PostSale(SaleJson: Text): Text
    var
        DraftNo: Code[20];
        ResponseJson: Text;
    begin
        ExecutePostSale(SaleJson, DraftNo, ResponseJson, false, false);
        exit(ResponseJson);
    end;

    procedure PostSaleV2(SaleJson: Text): Text
    begin
        exit(PostSale(SaleJson));
    end;

    procedure PostSaleV3(SaleJson: Text): Text
    begin
        exit(PostSale(SaleJson));
    end;

    procedure PostSaleV4(SaleJson: Text): Text
    begin
        exit(PostSale(SaleJson));
    end;

    procedure PostSaleV5(SaleJson: Text): Text
    var
        DraftNo: Code[20];
        ResponseJson: Text;
    begin
        ExecutePostSale(SaleJson, DraftNo, ResponseJson, true, false);
        exit(ResponseJson);
    end;

    procedure GetLocationBranchDimension(LocationCode: Code[10]): Code[20]
    var
        GeneralLedgerSetup: Record "General Ledger Setup";
        DefaultDimension: Record "Default Dimension";
    begin
        GeneralLedgerSetup.Get();
        if GeneralLedgerSetup."Global Dimension 1 Code" = '' then
            exit('');
        if DefaultDimension.Get(Database::Location, LocationCode, GeneralLedgerSetup."Global Dimension 1 Code") then
            exit(DefaultDimension."Dimension Value Code");
        exit('');
    end;

    procedure ApplyConfirmedMpesaPaymentV2(PaymentJson: Text): Text
    begin
        exit(ApplyConfirmedMpesaPayment(PaymentJson));
    end;

    procedure ApplyConfirmedMpesaPayment(PaymentJson: Text): Text
    begin
        exit(ApplyPosPayment(PaymentJson));
    end;

    procedure ApplyConfirmedMpesaPaymentV3(PaymentJson: Text): Text
    begin
        exit(ApplyPosPaymentV2(PaymentJson));
    end;

    procedure GetPosPaymentCapabilities(): Text
    begin
        exit('{"success":true,"unappliedPayments":true}');
    end;

    procedure ApplyPosPayment(PaymentJson: Text): Text
    begin
        exit(ApplyPosPaymentInternal(PaymentJson, false));
    end;

    procedure ApplyPosPaymentV2(PaymentJson: Text): Text
    begin
        exit(ApplyPosPaymentInternal(PaymentJson, true));
    end;

    local procedure ApplyPosPaymentInternal(PaymentJson: Text; AllowUnapplied: Boolean): Text
    var
        Payload: JsonObject;
        Result: JsonObject;
        Invoice: Record "Sales Invoice Header";
        InvoiceEntry: Record "Cust. Ledger Entry";
        PaymentEntry: Record "Cust. Ledger Entry";
        PaymentMethod: Record "Payment Method";
        SourceCodeSetup: Record "Source Code Setup";
        JournalLine: Record "Gen. Journal Line" temporary;
        JournalPost: Codeunit "Gen. Jnl.-Post Line";
        Receipt: Code[20];
        MethodCode: Code[10];
        Amount: Decimal;
        ChangeAmount: Decimal;
        UnappliedAmount: Decimal;
        ApplyAmount: Decimal;
        ChangeMethodCode: Code[10];
        AlreadyPosted: Boolean;
        Response: Text;
    begin
        Payload.ReadFrom(PaymentJson);
        FindPostedInvoiceById(GetRequiredText(Payload, 'invoiceId'), Invoice);
        CheckPosLocalCurrency(Invoice."Currency Code", Invoice."Currency Factor");
        if StrLen(GetRequiredText(Payload, 'receiptNumber')) > MaxStrLen(Receipt) then
            Error('The POS receipt number exceeds the BC document number length.');
        Receipt := GetRequiredText(Payload, 'receiptNumber');
        if StrLen(GetRequiredText(Payload, 'paymentMethodCode')) > MaxStrLen(MethodCode) then
            Error('The POS Payment Method Code exceeds the BC code length.');
        MethodCode := GetRequiredText(Payload, 'paymentMethodCode');
        Amount := GetRequiredDecimal(Payload, 'amount');
        if Amount <= 0 then
            Error('The POS payment amount must be positive.');
        ChangeAmount := GetOptionalDecimal(Payload, 'changeAmount');
        if (ChangeAmount < 0) or (ChangeAmount > Amount) then
            Error('Cash change must be between zero and the POS receipt amount.');
        if AllowUnapplied then
            UnappliedAmount := GetOptionalDecimal(Payload, 'unappliedAmount');
        if (UnappliedAmount < 0) or (ChangeAmount + UnappliedAmount > Amount) then
            Error('The unapplied amount and cash change cannot exceed the POS receipt amount.');
        ApplyAmount := Amount - ChangeAmount - UnappliedAmount;
        if ChangeAmount > 0 then begin
            if StrLen(GetRequiredText(Payload, 'changePaymentMethodCode')) > MaxStrLen(ChangeMethodCode) then
                Error('The Cash Change Payment Method Code exceeds the BC code length.');
            ChangeMethodCode := GetRequiredText(Payload, 'changePaymentMethodCode');
            PaymentMethod.Get(ChangeMethodCode);
            PaymentMethod.TestField("Bal. Account No.");
        end;

        PaymentEntry.LockTable();
        PaymentEntry.SetRange("Document Type", PaymentEntry."Document Type"::Payment);
        PaymentEntry.SetRange("Document No.", Receipt);
        if PaymentEntry.FindFirst() then begin
            AlreadyPosted := true;
            if PaymentEntry.Count() <> 1 then
                Error('POS receipt %1 has multiple BC payment entries. Reconcile it in BC before retrying.', Receipt);
            PaymentEntry.TestField("Customer No.", Invoice."Bill-to Customer No.");
            PaymentEntry.TestField("External Document No.", Invoice."No.");
            PaymentEntry.TestField("Payment Method Code", MethodCode);
            PaymentEntry.TestField("Currency Code", Invoice."Currency Code");
            PaymentEntry.TestField(Reversed, false);
            PaymentEntry.CalcFields(Amount, "Remaining Amount");
            if Round(PaymentEntry.Amount + Amount, 0.01) <> 0 then
                Error('POS receipt %1 already exists with a different amount.', Receipt);
            if Round(PaymentEntry."Remaining Amount" + UnappliedAmount, 0.01) <> 0 then
                Error('POS receipt %1 has an unexpected remaining amount. Reconcile it in BC before retrying.', Receipt);
        end else begin
            InvoiceEntry.SetRange("Customer No.", Invoice."Bill-to Customer No.");
            InvoiceEntry.SetRange("Document Type", InvoiceEntry."Document Type"::Invoice);
            InvoiceEntry.SetRange("Document No.", Invoice."No.");
            InvoiceEntry.FindFirst();
            InvoiceEntry.TestField("Currency Code", Invoice."Currency Code");
            InvoiceEntry.CalcFields("Remaining Amount");
            if (ApplyAmount > 0) and
                (not InvoiceEntry.Open or (ApplyAmount > Round(InvoiceEntry."Remaining Amount", 0.01))) then
                Error('POS payment exceeds the remaining balance of invoice %1.', Invoice."No.");
            PaymentMethod.Get(MethodCode);
            PaymentMethod.TestField("Bal. Account No.");
            SourceCodeSetup.Get();
            JournalLine.Init();
            JournalLine."Journal Template Name" := 'POSPAYMENT';
            JournalLine."Journal Batch Name" := 'POSPAYMENT';
            JournalLine.Validate("Posting Date", GetRequiredDate(Payload, 'postingDate'));
            JournalLine.Validate("Document Type", JournalLine."Document Type"::Payment);
            JournalLine."Document No." := Receipt;
            JournalLine."External Document No." := Invoice."No.";
            JournalLine.Validate("Account Type", JournalLine."Account Type"::Customer);
            JournalLine.Validate("Account No.", Invoice."Bill-to Customer No.");
            JournalLine.Validate("Currency Code", Invoice."Currency Code");
            JournalLine.Validate("Payment Method Code", MethodCode);
            case PaymentMethod."Bal. Account Type" of
                PaymentMethod."Bal. Account Type"::"Bank Account":
                    JournalLine.Validate("Bal. Account Type", JournalLine."Bal. Account Type"::"Bank Account");
                PaymentMethod."Bal. Account Type"::"G/L Account":
                    JournalLine.Validate("Bal. Account Type", JournalLine."Bal. Account Type"::"G/L Account");
                else
                    Error('The POS payment method must balance to a bank or G/L account.');
            end;
            JournalLine.Validate("Bal. Account No.", PaymentMethod."Bal. Account No.");
            JournalLine.Validate(Amount, -Amount);
            if ApplyAmount > 0 then begin
                JournalLine.Validate("Applies-to Doc. Type", JournalLine."Applies-to Doc. Type"::Invoice);
                JournalLine.Validate("Applies-to Doc. No.", Invoice."No.");
                if (ChangeAmount > 0) or (UnappliedAmount > 0) then begin
                    InvoiceEntry.Get(InvoiceEntry."Entry No.");
                    InvoiceEntry.CalcFields("Remaining Amount");
                    InvoiceEntry.Validate("Amount to Apply", ApplyAmount);
                    InvoiceEntry.Modify(true);
                end;
            end;
            JournalLine.Validate("Shortcut Dimension 1 Code", Invoice."Shortcut Dimension 1 Code");
            JournalLine.Validate("Shortcut Dimension 2 Code", Invoice."Shortcut Dimension 2 Code");
            JournalLine."Dimension Set ID" := Invoice."Dimension Set ID";
            JournalLine."Source Code" := SourceCodeSetup."General Journal";
            JournalLine.Description := CopyStr('POS payment ' + Receipt, 1, MaxStrLen(JournalLine.Description));
            JournalLine.TestField("Currency Code", Invoice."Currency Code");
            CheckPosLocalCurrency(JournalLine."Currency Code", JournalLine."Currency Factor");
            JournalPost.RunWithCheck(JournalLine);
        end;
        VerifyOrPostPosCashRefund(Invoice, Receipt, ChangeAmount, ChangeMethodCode,
            GetRequiredDate(Payload, 'postingDate'), AlreadyPosted);
        Result.Add('success', true);
        Result.Add('receiptNumber', Receipt);
        Result.Add('invoiceNumber', Invoice."No.");
        Result.WriteTo(Response);
        exit(Response);
    end;

    local procedure VerifyOrPostPosCashRefund(Invoice: Record "Sales Invoice Header"; Receipt: Code[20]; ChangeAmount: Decimal; MethodCode: Code[10]; PostingDate: Date; AlreadyPosted: Boolean)
    var
        RefundEntry: Record "Cust. Ledger Entry";
        PaymentEntry: Record "Cust. Ledger Entry";
        PaymentMethod: Record "Payment Method";
        SourceCodeSetup: Record "Source Code Setup";
        JournalLine: Record "Gen. Journal Line" temporary;
        JournalPost: Codeunit "Gen. Jnl.-Post Line";
    begin
        RefundEntry.SetRange("Document Type", RefundEntry."Document Type"::Refund);
        RefundEntry.SetRange("Document No.", Receipt);
        if RefundEntry.FindFirst() then begin
            if RefundEntry.Count() <> 1 then
                Error('POS receipt %1 has multiple cash refunds. Reconcile it in BC.', Receipt);
            RefundEntry.TestField("Customer No.", Invoice."Bill-to Customer No.");
            RefundEntry.TestField("External Document No.", Invoice."No.");
            RefundEntry.TestField("Payment Method Code", MethodCode);
            RefundEntry.TestField("Currency Code", Invoice."Currency Code");
            RefundEntry.TestField(Reversed, false);
            RefundEntry.CalcFields(Amount, "Remaining Amount");
            if (Round(RefundEntry.Amount - ChangeAmount, 0.01) <> 0) or (Round(RefundEntry."Remaining Amount", 0.01) <> 0) then
                Error('The existing cash refund for POS receipt %1 does not match the applied change.', Receipt);
            exit;
        end;
        if ChangeAmount = 0 then
            exit;
        if AlreadyPosted then
            Error('POS receipt %1 is already posted without its expected cash refund. Reconcile it in BC.', Receipt);
        PaymentEntry.SetRange("Document Type", PaymentEntry."Document Type"::Payment);
        PaymentEntry.SetRange("Document No.", Receipt);
        PaymentEntry.SetRange("Customer No.", Invoice."Bill-to Customer No.");
        PaymentEntry.FindFirst();
        PaymentEntry.TestField("Currency Code", Invoice."Currency Code");
        PaymentEntry.CalcFields("Remaining Amount");
        if Round(PaymentEntry."Remaining Amount" + ChangeAmount, 0.01) <> 0 then
            Error('The unapplied POS receipt balance does not match the cash change. No refund was posted.');
        PaymentMethod.Get(MethodCode);
        PaymentMethod.TestField("Bal. Account No.");
        SourceCodeSetup.Get();
        JournalLine.Init();
        JournalLine.Validate("Posting Date", PostingDate);
        JournalLine.Validate("Document Type", JournalLine."Document Type"::Refund);
        JournalLine."Document No." := Receipt;
        JournalLine."External Document No." := Invoice."No.";
        JournalLine.Validate("Account Type", JournalLine."Account Type"::Customer);
        JournalLine.Validate("Account No.", Invoice."Bill-to Customer No.");
        JournalLine.Validate("Currency Code", Invoice."Currency Code");
        JournalLine.Validate("Payment Method Code", MethodCode);
        case PaymentMethod."Bal. Account Type" of
            PaymentMethod."Bal. Account Type"::"Bank Account":
                JournalLine.Validate("Bal. Account Type", JournalLine."Bal. Account Type"::"Bank Account");
            PaymentMethod."Bal. Account Type"::"G/L Account":
                JournalLine.Validate("Bal. Account Type", JournalLine."Bal. Account Type"::"G/L Account");
            else
                Error('The cash change payment method must balance to a bank or G/L cash account.');
        end;
        JournalLine.Validate("Bal. Account No.", PaymentMethod."Bal. Account No.");
        JournalLine.Validate(Amount, ChangeAmount);
        JournalLine.Validate("Applies-to Doc. Type", JournalLine."Applies-to Doc. Type"::Payment);
        JournalLine.Validate("Applies-to Doc. No.", Receipt);
        JournalLine.Validate("Shortcut Dimension 1 Code", Invoice."Shortcut Dimension 1 Code");
        JournalLine.Validate("Shortcut Dimension 2 Code", Invoice."Shortcut Dimension 2 Code");
        JournalLine."Dimension Set ID" := Invoice."Dimension Set ID";
        JournalLine."Source Code" := SourceCodeSetup."General Journal";
        JournalLine.Description := CopyStr('POS cash change ' + Receipt, 1, MaxStrLen(JournalLine.Description));
        JournalLine.TestField("Currency Code", Invoice."Currency Code");
        CheckPosLocalCurrency(JournalLine."Currency Code", JournalLine."Currency Factor");
        JournalPost.RunWithCheck(JournalLine);
        PaymentEntry.CalcFields("Remaining Amount");
        if Round(PaymentEntry."Remaining Amount", 0.01) <> 0 then
            Error('The POS cash refund was not fully applied.');
    end;

    procedure GetPostedInvoicePdf(InvoiceId: Text): Text
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
    begin
        FindPostedInvoiceById(InvoiceId, SalesInvoiceHeader);
        exit(PostedInvoicePdfResponse(SalesInvoiceHeader));
    end;

    procedure GetPostedInvoicePdfV2(InvoiceId: Text; ReportId: Integer): Text
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
    begin
        FindPostedInvoiceById(InvoiceId, SalesInvoiceHeader);
        if ReportId <= 0 then
            exit(PostedInvoicePdfResponse(SalesInvoiceHeader));
        exit(PostedInvoiceReportPdfResponse(SalesInvoiceHeader, ReportId));
    end;

    procedure GetPostedInvoicePdfV3(InvoiceId: Text; RegisteredReportId: Integer; UnregisteredReportId: Integer): Text
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
        ReportId: Integer;
    begin
        FindPostedInvoiceById(InvoiceId, SalesInvoiceHeader);
        if CustomerIsRegistered(SalesInvoiceHeader."Bill-to Customer No.") then
            ReportId := RegisteredReportId
        else
            ReportId := UnregisteredReportId;
        if ReportId <= 0 then
            exit(PostedInvoicePdfResponse(SalesInvoiceHeader));
        exit(PostedInvoiceReportPdfResponse(SalesInvoiceHeader, ReportId));
    end;

    /// <summary>
    /// Authorizes a reprint before POS renders the report. The report's
    /// standard "Sales Inv.-Printed" processing increments "No. Printed";
    /// incrementing it here as well causes one copy number to be skipped.
    /// Raise an Error from the OnBeforeAuthorizePostedInvoiceReprint
    /// subscriber (or from a "Sales Inv.-Printed" subscriber) to refuse the
    /// reprint; the POS then shows the error and prints nothing.
    /// </summary>
    procedure AuthorizePostedInvoiceReprint(InvoiceId: Text): Text
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
        Response: JsonObject;
        ResponseText: Text;
    begin
        FindPostedInvoiceById(InvoiceId, SalesInvoiceHeader);
        OnBeforeAuthorizePostedInvoiceReprint(SalesInvoiceHeader);
        Response.Add('success', true);
        Response.Add('id', Format(SalesInvoiceHeader.SystemId));
        Response.Add('number', SalesInvoiceHeader."No.");
        Response.Add('noPrinted', SalesInvoiceHeader."No. Printed");
        Response.WriteTo(ResponseText);
        exit(ResponseText);
    end;

    [IntegrationEvent(false, false)]
    local procedure OnBeforeAuthorizePostedInvoiceReprint(var SalesInvoiceHeader: Record "Sales Invoice Header")
    begin
    end;

    local procedure CustomerIsRegistered(CustomerNo: Code[20]): Boolean
    var
        Customer: Record Customer;
        CustomerRecRef: RecordRef;
        FlagFieldRef: FieldRef;
        FlagFieldNo: Integer;
        IsRegistered: Boolean;
    begin
        if CustomerNo = '' then
            exit(false);
        if not Customer.Get(CustomerNo) then
            exit(false);

        FlagFieldNo := FindRegisteredFlagFieldNo();
        if FlagFieldNo = 0 then
            Error('No boolean "Registered" field was found on the Business Central Customer table.');

        CustomerRecRef.GetTable(Customer);
        FlagFieldRef := CustomerRecRef.Field(FlagFieldNo);
        IsRegistered := FlagFieldRef.Value();
        exit(IsRegistered);
    end;

    local procedure FindRegisteredFlagFieldNo(): Integer
    var
        FieldRec: Record Field;
    begin
        // Resolve the custom "Registered" flag dynamically so this extension
        // does not need a compile-time dependency on the extension owning it.
        FieldRec.SetRange(TableNo, Database::Customer);
        FieldRec.SetRange(Type, FieldRec.Type::Boolean);
        FieldRec.SetRange(FieldName, 'Registered');
        if FieldRec.FindFirst() then
            exit(FieldRec."No.");

        FieldRec.SetRange(FieldName);
        FieldRec.SetFilter(FieldName, '@*registered*');
        if FieldRec.FindFirst() then
            exit(FieldRec."No.");

        exit(0);
    end;

    local procedure GetBranchCodeFromLocation(Location: Record Location): Text
    var
        LocationRecRef: RecordRef;
        BranchFieldRef: FieldRef;
        BranchFieldNo: Integer;
    begin
        BranchFieldNo := FindBranchCodeFieldNo(Database::Location);
        if BranchFieldNo = 0 then
            exit('');
        LocationRecRef.GetTable(Location);
        BranchFieldRef := LocationRecRef.Field(BranchFieldNo);
        exit(Format(BranchFieldRef.Value()));
    end;

    local procedure ApplyBranchCodeToHeader(var SalesHeader: Record "Sales Header"; BranchCode: Text)
    var
        HeaderRecRef: RecordRef;
    begin
        if BranchCode = '' then
            exit;
        HeaderRecRef.GetTable(SalesHeader);
        if SetBranchCodeField(HeaderRecRef, FindBranchCodeFieldNo(Database::"Sales Header"), BranchCode) then
            HeaderRecRef.SetTable(SalesHeader);
    end;

    local procedure SetBranchCodeField(var RecRef: RecordRef; BranchFieldNo: Integer; BranchCode: Text): Boolean
    var
        BranchFieldRef: FieldRef;
    begin
        if (BranchFieldNo = 0) or (BranchCode = '') then
            exit(false);
        BranchFieldRef := RecRef.Field(BranchFieldNo);
        BranchFieldRef.Validate(CopyStr(BranchCode, 1, BranchFieldRef.Length()));
        exit(true);
    end;

    local procedure FindBranchCodeFieldNo(TableNo: Integer): Integer
    var
        FieldRec: Record Field;
    begin
        // The Branch Code is a customization; resolve it dynamically so this
        // extension needs no compile-time dependency on the extension owning it.
        FieldRec.SetRange(TableNo, TableNo);
        FieldRec.SetRange(FieldName, 'Branch Code');
        if FieldRec.FindFirst() then
            exit(FieldRec."No.");

        FieldRec.SetRange(FieldName);
        FieldRec.SetFilter(FieldName, '@*branch*code*');
        if FieldRec.FindFirst() then
            exit(FieldRec."No.");

        exit(0);
    end;

    local procedure FindPostedInvoiceById(InvoiceId: Text; var SalesInvoiceHeader: Record "Sales Invoice Header")
    var
        InvoiceSystemId: Guid;
    begin
        InvoiceId := DelChr(InvoiceId, '<>', ' ');
        if InvoiceId = '' then
            Error('The posted sales invoice id is required.');

        if Evaluate(InvoiceSystemId, InvoiceId) then
            if SalesInvoiceHeader.GetBySystemId(InvoiceSystemId) then
                exit;

        if SalesInvoiceHeader.Get(CopyStr(InvoiceId, 1, MaxStrLen(SalesInvoiceHeader."No."))) then
            exit;

        Error('Posted sales invoice %1 was not found in Business Central.', InvoiceId);
    end;

    local procedure PostedInvoicePdfResponse(SalesInvoiceHeader: Record "Sales Invoice Header"): Text
    var
        ReportSelections: Record "Report Selections";
        TempBlob: Codeunit "Temp Blob";
    begin
        SalesInvoiceHeader.SetRecFilter();
        // Render through the same report-selection pipeline as the posted
        // invoice Print action so the PDF uses the configured report and any
        // per-customer custom report layouts, not the Print/Send API default.
        ReportSelections.GetPdfReportForCust(
            TempBlob,
            Enum::"Report Selection Usage"::"S.Invoice",
            SalesInvoiceHeader,
            SalesInvoiceHeader."Bill-to Customer No.");
        if not TempBlob.HasValue() then
            Error('Business Central rendered an empty report PDF for posted invoice %1.', SalesInvoiceHeader."No.");
        exit(BuildPdfResponse(SalesInvoiceHeader, TempBlob, 0));
    end;

    local procedure PostedInvoiceReportPdfResponse(SalesInvoiceHeader: Record "Sales Invoice Header"; ReportId: Integer): Text
    var
        TempBlob: Codeunit "Temp Blob";
        InvoiceRecordRef: RecordRef;
        PdfOutStream: OutStream;
    begin
        SalesInvoiceHeader.SetRecFilter();
        InvoiceRecordRef.GetTable(SalesInvoiceHeader);
        TempBlob.CreateOutStream(PdfOutStream);
        // Renders the specific report object with its active layout, exactly
        // as running that report directly in Business Central.
        Report.SaveAs(ReportId, '', ReportFormat::Pdf, PdfOutStream, InvoiceRecordRef);
        if not TempBlob.HasValue() then
            Error('Business Central rendered an empty PDF with report %1 for posted invoice %2.', ReportId, SalesInvoiceHeader."No.");
        exit(BuildPdfResponse(SalesInvoiceHeader, TempBlob, ReportId));
    end;

    local procedure BuildPdfResponse(SalesInvoiceHeader: Record "Sales Invoice Header"; var TempBlob: Codeunit "Temp Blob"; ReportId: Integer): Text
    var
        Base64Convert: Codeunit "Base64 Convert";
        PdfInStream: InStream;
        Response: JsonObject;
        ResponseText: Text;
    begin
        TempBlob.CreateInStream(PdfInStream);
        Response.Add('success', true);
        Response.Add('id', Format(SalesInvoiceHeader.SystemId));
        Response.Add('number', SalesInvoiceHeader."No.");
        Response.Add('reportId', ReportId);
        Response.Add('pdfBase64', Base64Convert.ToBase64(PdfInStream));
        Response.WriteTo(ResponseText);
        exit(ResponseText);
    end;

    local procedure ExecutePostSale(SaleJson: Text; var DraftNo: Code[20]; var ResponseJson: Text; UsePosLocation: Boolean; GuardedSale: Boolean)
    var
        SalesHeader: Record "Sales Header";
        Payload: JsonObject;
    begin
        PrepareSale(SaleJson, DraftNo, ResponseJson, UsePosLocation, GuardedSale, SalesHeader);
        if ResponseJson <> '' then
            exit;
        Payload.ReadFrom(SaleJson);
        PostPreparedSale(SalesHeader, DraftNo, ResponseJson, GetOptionalBoolean(Payload, 'allocateItemTracking'), GuardedSale);
    end;

    [CommitBehavior(CommitBehavior::Error)]
    procedure PrepareGuardedSale(SaleJson: Text; var DraftNo: Code[20])
    var
        SalesHeader: Record "Sales Header";
        Payload: JsonObject;
        ResponseJson: Text;
    begin
        Payload.ReadFrom(SaleJson);
        PrepareSale(SaleJson, DraftNo, ResponseJson, GetOptionalBoolean(Payload, 'usePosLocation'), true, SalesHeader);
        if GetOptionalBoolean(Payload, 'allocateItemTracking') then
            AllocateItemTracking(SalesHeader);
        EnsurePostingNumbersAvailable(SalesHeader);
    end;

    procedure GetPriceValidationItem(var ItemNumber: Code[20]; var ItemDescription: Text)
    begin
        ItemNumber := PriceValidationItemNumber;
        ItemDescription := PriceValidationItemDescription;
    end;

    local procedure PrepareSale(SaleJson: Text; var DraftNo: Code[20]; var ResponseJson: Text; UsePosLocation: Boolean; GuardedSale: Boolean; var SalesHeader: Record "Sales Header")
    var
        Customer: Record Customer;
        Currency: Record Currency;
        Location: Record Location;
        SalesSetup: Record "Sales & Receivables Setup";
        SalesInvoiceHeader: Record "Sales Invoice Header";
        Salesperson: Record "Salesperson/Purchaser";
        Lines: JsonArray;
        Payload: JsonObject;
        CustomerNumber: Code[20];
        ExternalDocumentNumber: Code[35];
        LocationCode: Code[10];
        ValidateVat: Boolean;
        BranchCode: Text;
        BranchDimension: Code[20];
        PosUserName: Text;
        CustomerKraPin: Text;
        PostingDate: Date;
        SalespersonCode: Code[20];
        DocumentTotal: Decimal;
    begin
        Clear(PriceValidationItemNumber);
        Clear(PriceValidationItemDescription);
        Payload.ReadFrom(SaleJson);
        ExternalDocumentNumber := CopyStr(GetRequiredText(Payload, 'externalDocumentNumber'), 1, MaxStrLen(ExternalDocumentNumber));
        CustomerNumber := CopyStr(GetRequiredText(Payload, 'customerNumber'), 1, MaxStrLen(CustomerNumber));
        SalespersonCode := CopyStr(GetRequiredText(Payload, 'salespersonCode'), 1, MaxStrLen(SalespersonCode));
        LocationCode := CopyStr(GetRequiredText(Payload, 'locationCode'), 1, MaxStrLen(LocationCode));
        PostingDate := GetRequiredDate(Payload, 'postingDate');
        ValidateVat := GetOptionalBoolean(Payload, 'validateVat');
        PosUserName := GetOptionalText(Payload, 'posUserName');
        CustomerKraPin := GetOptionalText(Payload, 'customerKraPin');
        Lines := GetRequiredArray(Payload, 'lines');

        Customer.Get(CustomerNumber);
        // The customer's assigned BC Location Code wins; the POS-mapped
        // location is only the fallback for customers without one.
        if not UsePosLocation and (Customer."Location Code" <> '') then
            LocationCode := Customer."Location Code";
        Salesperson.Get(SalespersonCode);
        Salesperson.TestField(Blocked, false);
        Location.Get(LocationCode);

        if not GuardedSale then
            if FindPostedInvoice(ExternalDocumentNumber, CustomerNumber, SalesInvoiceHeader) then begin
                ResponseJson := PostedInvoiceResponse(SalesInvoiceHeader);
                exit;
            end;

        // The Branch Code goes hand in hand with the chosen location.
        if UsePosLocation then begin
            BranchDimension := Customer."Global Dimension 1 Code";
            if BranchDimension = '' then
                BranchDimension := GetLocationBranchDimension(LocationCode);
            if BranchDimension = '' then
                Error('Customer %1 and location %2 do not have a default branch dimension.', CustomerNumber, LocationCode);
        end else
            BranchCode := GetBranchCodeFromLocation(Location);

        if not GuardedSale then
            DeleteExistingDraft(ExternalDocumentNumber, CustomerNumber);
        SalesHeader.Init();
        SalesHeader.Validate("Document Type", SalesHeader."Document Type"::Order);
        SalesHeader.Insert(true);
        DraftNo := SalesHeader."No.";
        SalesHeader.Validate("Sell-to Customer No.", CustomerNumber);
        if ValidateVat then begin
            SalesHeader.TestField("Currency Code", GetOptionalText(Payload, 'documentCurrencyCode'));
            SalesHeader.Validate("Prices Including VAT", false);
        end;
        SalesHeader.Validate("Posting Date", PostingDate);
        SalesHeader.Validate("Document Date", PostingDate);
        SalesHeader.Validate("External Document No.", ExternalDocumentNumber);
        if CustomerKraPin <> '' then
            SalesHeader.Validate("VAT Registration No.", CopyStr(CustomerKraPin, 1, MaxStrLen(SalesHeader."VAT Registration No.")));
        SalesHeader.Validate("Salesperson Code", SalespersonCode);
        SalesHeader.Validate("Location Code", LocationCode);
        SalesHeader."Location Code" := LocationCode;
        // The POS cashier's name travels on "Your Reference" so every posted
        // document links back to the user who made the sale.
        if PosUserName <> '' then
            SalesHeader.Validate("Your Reference", CopyStr(PosUserName, 1, MaxStrLen(SalesHeader."Your Reference")));
        if UsePosLocation then
            SalesHeader.Validate("Shortcut Dimension 1 Code", BranchDimension)
        else
            ApplyBranchCodeToHeader(SalesHeader, BranchCode);
        SalesHeader.Ship := true;
        SalesHeader.Invoice := true;
        SalesHeader.Modify(true);
        SalesHeader.Get(SalesHeader."Document Type"::Order, DraftNo);
        SalesHeader.TestField("Location Code", LocationCode);
        if ValidateVat then begin
            SalesHeader.TestField("Currency Code", GetOptionalText(Payload, 'documentCurrencyCode'));
            CheckPosLocalCurrency(SalesHeader."Currency Code", SalesHeader."Currency Factor");
        end;

        InsertLines(SalesHeader, Lines, LocationCode, BranchCode, BranchDimension, ValidateVat, GuardedSale);
        SalesHeader.Get(SalesHeader."Document Type"::Order, DraftNo);
        if ValidateVat then begin
            SalesHeader.TestField("VAT Base Discount %", 0);
            SalesHeader.CalcFields("Amount Including VAT");
            DocumentTotal := SalesHeader."Amount Including VAT";
            Currency.Initialize(SalesHeader."Currency Code");
            SalesSetup.Get();
            if SalesSetup."Invoice Rounding" then
                DocumentTotal := Round(DocumentTotal, Currency."Invoice Rounding Precision", Currency.InvoiceRoundingDirection());
            if Abs(Round(DocumentTotal, 0.01) - Round(GetRequiredDecimal(Payload, 'expectedTotalIncludingVat'), 0.01)) > 0.01 then
                Error('BC total including VAT %1 does not match POS total %2. Synchronize VAT and reconcile prices, discounts and charges before posting.',
                    DocumentTotal, GetRequiredDecimal(Payload, 'expectedTotalIncludingVat'));
        end;
        SalesHeader."Location Code" := LocationCode;
        SalesHeader.Modify(false);
        SalesHeader.TestField("Location Code", LocationCode);
    end;

    local procedure PostPreparedSale(SalesHeader: Record "Sales Header"; var DraftNo: Code[20]; var ResponseJson: Text; AllocateTracking: Boolean; GuardedSale: Boolean)
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
        ExternalDocumentNumber: Code[35];
        CustomerNumber: Code[20];
    begin
        ExternalDocumentNumber := SalesHeader."External Document No.";
        CustomerNumber := SalesHeader."Sell-to Customer No.";
        if not GuardedSale then begin
            if AllocateTracking then
                AllocateItemTracking(SalesHeader);
            EnsurePostingNumbersAvailable(SalesHeader);
        end;
        SalesHeader.SendToPosting(Codeunit::"Sales-Post");

        if GuardedSale then begin
            SalesInvoiceHeader.Reset();
            SalesInvoiceHeader.SetRange("Order No.", DraftNo);
            if not SalesInvoiceHeader.FindFirst() then
                Error('Business Central posted the POS sale but its posted invoice could not be resolved.');
            if SalesInvoiceHeader.Next() <> 0 then
                Error('More than one posted invoice was found for this POS order. Reconcile it before retrying.');
            SalesInvoiceHeader.FindFirst();
        end else
            if not FindPostedInvoice(ExternalDocumentNumber, CustomerNumber, SalesInvoiceHeader) then
                Error('Business Central posted the POS sale but the posted invoice could not be resolved.');

        ResponseJson := PostedInvoiceResponse(SalesInvoiceHeader);
        DraftNo := '';
    end;

    local procedure CheckPosLocalCurrency(CurrencyCode: Code[10]; CurrencyFactor: Decimal)
    var
        GeneralLedgerSetup: Record "General Ledger Setup";
    begin
        if CurrencyCode = '' then
            exit;
        GeneralLedgerSetup.Get();
        if CurrencyCode <> GeneralLedgerSetup."LCY Code" then
            Error('POS supports only BC local currency %1; document currency is %2.', GeneralLedgerSetup."LCY Code", CurrencyCode);
        if Round(CurrencyFactor - 1, 0.00000001) <> 0 then
            Error('POS local-currency documents require a 1:1 currency factor. BC currency %1 has factor %2.', CurrencyCode, CurrencyFactor);
    end;

    local procedure InsertLines(SalesHeader: Record "Sales Header"; Lines: JsonArray; LocationCode: Code[10]; BranchCode: Text; BranchDimension: Code[20]; ValidateVat: Boolean; GuardedSale: Boolean)
    var
        Item: Record Item;
        ItemUnitOfMeasure: Record "Item Unit of Measure";
        SalesLine: Record "Sales Line";
        LineRecRef: RecordRef;
        LineObject: JsonObject;
        LineToken: JsonToken;
        BonusQuantity: Decimal;
        ExpectedQtyPerUnit: Decimal;
        ExpectedBaseQuantity: Decimal;
        ChargedLineAmount: Decimal;
        ItemDiscountPercent: Decimal;
        DiscountAmount: Decimal;
        DiscountPercent: Decimal;
        ItemNumber: Code[20];
        LineBranchFieldNo: Integer;
        LineIndex: Integer;
        LineNo: Integer;
        Quantity: Decimal;
        UnitOfMeasureCode: Code[10];
        UnitPrice: Decimal;
    begin
        if Lines.Count() = 0 then
            Error('The POS sale must contain at least one line.');

        if BranchCode <> '' then
            LineBranchFieldNo := FindBranchCodeFieldNo(Database::"Sales Line");

        for LineIndex := 0 to Lines.Count() - 1 do begin
            Lines.Get(LineIndex, LineToken);
            LineObject := LineToken.AsObject();
            ItemNumber := CopyStr(GetRequiredText(LineObject, 'lineObjectNumber'), 1, MaxStrLen(ItemNumber));
            UnitOfMeasureCode := CopyStr(GetOptionalText(LineObject, 'unitOfMeasureCode'), 1, MaxStrLen(UnitOfMeasureCode));
            Quantity := GetRequiredDecimal(LineObject, 'quantity');
            BonusQuantity := GetOptionalDecimal(LineObject, 'bonusQuantity');
            ExpectedQtyPerUnit := GetOptionalDecimal(LineObject, 'expectedQtyPerUnit');
            ExpectedBaseQuantity := GetOptionalDecimal(LineObject, 'expectedBaseQuantity');
            UnitPrice := GetRequiredDecimal(LineObject, 'unitPrice');
            DiscountPercent := GetOptionalDecimal(LineObject, 'discountPercent');
            DiscountAmount := GetOptionalDecimal(LineObject, 'discountAmount');

            if Quantity <= 0 then
                Error('POS sale quantity must be greater than zero for item %1.', ItemNumber);
            if BonusQuantity < 0 then
                Error('POS bonus quantity cannot be negative for item %1.', ItemNumber);
            if ((BonusQuantity <> 0) or (ExpectedQtyPerUnit <> 0) or (ExpectedBaseQuantity <> 0)) and not GuardedSale then
                Error('POS priced and bonus sales require guarded posting.');
            if ((BonusQuantity <> 0) or (ExpectedBaseQuantity <> 0)) and
               ((ExpectedQtyPerUnit <= 0) or (ExpectedBaseQuantity <= 0))
            then
                Error('POS item %1 requires its original unit conversion and base quantity.', ItemNumber);
            Item.Get(ItemNumber);
            PriceValidationItemNumber := ItemNumber;
            PriceValidationItemDescription := Item.Description;
            if UnitOfMeasureCode = '' then
                UnitOfMeasureCode := Item."Base Unit of Measure";
            if not ItemUnitOfMeasure.Get(ItemNumber, UnitOfMeasureCode) then
                Error('POS sale unit %1 is not configured for item %2 in Business Central.', UnitOfMeasureCode, ItemNumber);
            if ExpectedQtyPerUnit < 0 then
                Error('POS unit conversion cannot be negative for item %1.', ItemNumber);
            if (ExpectedQtyPerUnit <> 0) and (ItemUnitOfMeasure."Qty. per Unit of Measure" <> ExpectedQtyPerUnit) then
                Error('BC unit conversion for item %1 changed since the POS sale. Reconcile before posting.', ItemNumber);

            LineNo += 10000;
            SalesLine.Init();
            SalesLine."Document Type" := SalesHeader."Document Type";
            SalesLine."Document No." := SalesHeader."No.";
            SalesLine."Line No." := LineNo;
            SalesLine."Location Code" := LocationCode;
            SalesLine.Insert(true);
            SalesLine.Validate(Type, SalesLine.Type::Item);
            SalesLine.Validate("No.", ItemNumber);
            if ValidateVat then begin
                if SalesLine."VAT Prod. Posting Group" <> GetOptionalText(LineObject, 'vatProductPostingGroup') then
                    Error('BC VAT Prod. Posting Group differs from POS for item %1. Synchronize VAT before posting.', ItemNumber);
                if SalesLine."VAT Bus. Posting Group" <> GetOptionalText(LineObject, 'vatBusinessPostingGroup') then
                    Error('BC customer VAT Bus. Posting Group differs from POS for item %1. Synchronize VAT before posting.', ItemNumber);
                if SalesLine."VAT Calculation Type" <> SalesLine."VAT Calculation Type"::"Normal VAT" then
                    Error('Only Normal VAT calculation is supported for POS item %1.', ItemNumber);
                if SalesLine."VAT %" <> GetRequiredDecimal(LineObject, 'vatPercent') then
                    Error('BC VAT percentage differs from POS for item %1. Synchronize VAT before posting.', ItemNumber);
            end;
            SalesLine.Validate("Unit of Measure Code", UnitOfMeasureCode);
            SalesLine.Validate("Location Code", LocationCode);
            if BranchDimension <> '' then
                SalesLine.ValidateShortcutDimCode(1, BranchDimension);
            SalesLine.Validate(Quantity, Quantity);
            SalesLine.Validate("Unit Price", UnitPrice);
            if DiscountPercent <> 0 then
                SalesLine.Validate("Line Discount %", DiscountPercent)
            else
                if DiscountAmount <> 0 then
                    SalesLine.Validate("Line Discount Amount", DiscountAmount);
            if BonusQuantity <> 0 then begin
                ChargedLineAmount := SalesLine."Line Amount";
                ItemDiscountPercent := SalesLine."Line Discount %";
                SalesLine.Validate(Quantity, Quantity + BonusQuantity);
                SalesLine.Validate("Unit Price", UnitPrice);
                SalesLine.Validate("Line Amount", ChargedLineAmount);
                if (SalesLine.Quantity <> Quantity + BonusQuantity) or (SalesLine."Line Amount" <> ChargedLineAmount) then
                    Error('BC could not preserve the charged amount and total quantity for bonus item %1.', ItemNumber);
                SetBonusFields(SalesLine, BonusQuantity, UnitPrice, ItemDiscountPercent);
            end;
            if ExpectedQtyPerUnit <> 0 then begin
                if ExpectedBaseQuantity <= 0 then
                    Error('POS item %1 requires its original base quantity.', ItemNumber);
                if (SalesLine.Quantity <> Quantity + BonusQuantity) or (SalesLine."Quantity (Base)" <> ExpectedBaseQuantity) then
                    Error('BC quantity for item %1 differs from the POS physical quantity. Reconcile before posting.', ItemNumber);
            end;
            if LineBranchFieldNo <> 0 then begin
                LineRecRef.GetTable(SalesLine);
                if SetBranchCodeField(LineRecRef, LineBranchFieldNo, BranchCode) then
                    LineRecRef.SetTable(SalesLine);
            end;
            SalesLine.Modify(true);
            if ExpectedQtyPerUnit <> 0 then begin
                SalesLine.Get(SalesHeader."Document Type", SalesHeader."No.", LineNo);
                if (SalesLine.Quantity <> Quantity + BonusQuantity) or (SalesLine."Quantity (Base)" <> ExpectedBaseQuantity) then
                    Error('BC quantity for item %1 differs from the POS physical quantity. Reconcile before posting.', ItemNumber);
                if (BonusQuantity <> 0) and (SalesLine."Line Amount" <> ChargedLineAmount) then
                    Error('BC could not preserve the charged amount for bonus item %1.', ItemNumber);
            end;
            Clear(PriceValidationItemNumber);
            Clear(PriceValidationItemDescription);
        end;
    end;

    local procedure SetBonusFields(var SalesLine: Record "Sales Line"; BonusQuantity: Decimal; UnitPrice: Decimal; ItemDiscountPercent: Decimal)
    var
        LineRef: RecordRef;
        BonusField: FieldRef;
        BonusAmountField: FieldRef;
        ItemDiscountField: FieldRef;
        BonusDiscountField: FieldRef;
    begin
        LineRef.GetTable(SalesLine);
        if not LineRef.FieldExist(50107) or not LineRef.FieldExist(50108) or
           not LineRef.FieldExist(50109) or not LineRef.FieldExist(50170)
        then
            Error('The supported BC sales line bonus fields are required for POS bonus items.');
        BonusField := LineRef.Field(50107);
        BonusAmountField := LineRef.Field(50108);
        ItemDiscountField := LineRef.Field(50109);
        BonusDiscountField := LineRef.Field(50170);
        if (BonusField.Name <> 'Bonus') or (BonusField.Type <> FieldType::Decimal) or
           (BonusAmountField.Name <> 'Bonus Amount') or (BonusAmountField.Type <> FieldType::Decimal) or
           (ItemDiscountField.Name <> 'Item Discount') or (ItemDiscountField.Type <> FieldType::Decimal) or
           (BonusDiscountField.Name <> 'Bonus Discount %') or (BonusDiscountField.Type <> FieldType::Decimal)
        then
            Error('The BC sales line bonus fields do not match the supported setup.');
        BonusField.Value := BonusQuantity;
        BonusAmountField.Value := BonusQuantity * UnitPrice;
        ItemDiscountField.Value := ItemDiscountPercent;
        BonusDiscountField.Value := SalesLine."Line Discount %" - ItemDiscountPercent;
        LineRef.SetTable(SalesLine);
    end;

    /// <summary>
    /// Allocates item tracking (lot/serial/package) for every tracked item on
    /// the draft order before posting, mirroring the host environment's FEFO
    /// allocation: open positive ledger entries with the earliest expiration
    /// date are consumed first, then undated stock in entry order. Items
    /// without an Item Tracking Code are left untouched, so untracked
    /// environments post exactly as before.
    /// </summary>
    local procedure AllocateItemTracking(SalesHeader: Record "Sales Header")
    var
        Item: Record Item;
        SalesLine: Record "Sales Line";
    begin
        SalesLine.SetRange("Document Type", SalesHeader."Document Type");
        SalesLine.SetRange("Document No.", SalesHeader."No.");
        SalesLine.SetRange(Type, SalesLine.Type::Item);
        if not SalesLine.FindSet() then
            exit;
        repeat
            if (SalesLine."No." <> '') and (SalesLine."Quantity (Base)" > 0) then begin
                Item.Get(SalesLine."No.");
                if Item."Item Tracking Code" <> '' then
                    AllocateLineTracking(SalesLine);
            end;
        until SalesLine.Next() = 0;
    end;

    local procedure AllocateLineTracking(SalesLine: Record "Sales Line")
    var
        ReservationEntry: Record "Reservation Entry";
        LastEntryNo: Integer;
        RemainingQty: Decimal;
    begin
        ClearLineTracking(SalesLine);
        // Serialize entry-number assignment so concurrent POS postings never
        // collide on the same Reservation Entry number.
        ReservationEntry.LockTable();
        if ReservationEntry.FindLast() then
            LastEntryNo := ReservationEntry."Entry No.";
        RemainingQty := SalesLine."Quantity (Base)";
        RemainingQty := AllocateFromLedger(SalesLine, RemainingQty, true, LastEntryNo);
        if RemainingQty > 0 then
            RemainingQty := AllocateFromLedger(SalesLine, RemainingQty, false, LastEntryNo);
        if RemainingQty > 0 then
            Error(
                'Business Central could not allocate item tracking for item %1 at location %2: %3 of %4 units have no available tracked stock.',
                SalesLine."No.", SalesLine."Location Code", RemainingQty, SalesLine."Quantity (Base)");
    end;

    local procedure AllocateFromLedger(SalesLine: Record "Sales Line"; RemainingQty: Decimal; RequireExpiration: Boolean; var LastEntryNo: Integer): Decimal
    var
        ItemLedgerEntry: Record "Item Ledger Entry";
        TakeQty: Decimal;
    begin
        if RemainingQty <= 0 then
            exit(RemainingQty);
        ItemLedgerEntry.SetCurrentKey("Expiration Date", "Entry No.");
        ItemLedgerEntry.SetAscending("Expiration Date", true);
        ItemLedgerEntry.SetRange("Item No.", SalesLine."No.");
        ItemLedgerEntry.SetRange("Location Code", SalesLine."Location Code");
        ItemLedgerEntry.SetRange(Open, true);
        ItemLedgerEntry.SetRange(Positive, true);
        ItemLedgerEntry.SetFilter("Remaining Quantity", '>%1', 0);
        if RequireExpiration then
            ItemLedgerEntry.SetFilter("Expiration Date", '<>%1', 0D)
        else
            ItemLedgerEntry.SetRange("Expiration Date", 0D);
        if not ItemLedgerEntry.FindSet() then
            exit(RemainingQty);
        repeat
            TakeQty := ItemLedgerEntry."Remaining Quantity";
            if TakeQty > RemainingQty then
                TakeQty := RemainingQty;
            if TakeQty > 0 then begin
                InsertTrackingEntry(SalesLine, ItemLedgerEntry, TakeQty, LastEntryNo);
                RemainingQty -= TakeQty;
            end;
        until (ItemLedgerEntry.Next() = 0) or (RemainingQty <= 0);
        exit(RemainingQty);
    end;

    local procedure InsertTrackingEntry(SalesLine: Record "Sales Line"; ItemLedgerEntry: Record "Item Ledger Entry"; TakeQty: Decimal; var LastEntryNo: Integer)
    var
        ReservationEntry: Record "Reservation Entry";
    begin
        LastEntryNo += 1;
        ReservationEntry.Init();
        ReservationEntry."Entry No." := LastEntryNo;
        ReservationEntry.Positive := false;
        ReservationEntry."Item No." := SalesLine."No.";
        ReservationEntry."Variant Code" := SalesLine."Variant Code";
        ReservationEntry."Location Code" := SalesLine."Location Code";
        ReservationEntry."Reservation Status" := ReservationEntry."Reservation Status"::Surplus;
        ReservationEntry."Source Type" := Database::"Sales Line";
        ReservationEntry."Source Subtype" := SalesLine."Document Type".AsInteger();
        ReservationEntry."Source ID" := SalesLine."Document No.";
        ReservationEntry."Source Ref. No." := SalesLine."Line No.";
        ReservationEntry."Lot No." := ItemLedgerEntry."Lot No.";
        ReservationEntry."Serial No." := ItemLedgerEntry."Serial No.";
        ReservationEntry."Package No." := ItemLedgerEntry."Package No.";
        ReservationEntry."Expiration Date" := ItemLedgerEntry."Expiration Date";
        ReservationEntry."Created By" := CopyStr(UserId(), 1, MaxStrLen(ReservationEntry."Created By"));
        ReservationEntry."Creation Date" := Today();
        ReservationEntry."Shipment Date" := Today();
        ReservationEntry."Qty. per Unit of Measure" := 1;
        ReservationEntry.Quantity := -TakeQty;
        ReservationEntry."Quantity (Base)" := -TakeQty;
        ReservationEntry."Qty. to Handle (Base)" := -TakeQty;
        ReservationEntry."Qty. to Invoice (Base)" := -TakeQty;
        ReservationEntry."Item Tracking" := TrackingTypeFor(ReservationEntry);
        ReservationEntry.Insert(true);
    end;

    local procedure TrackingTypeFor(ReservationEntry: Record "Reservation Entry"): Enum "Item Tracking Entry Type"
    var
        HasLot: Boolean;
        HasPackage: Boolean;
        HasSerial: Boolean;
    begin
        HasLot := ReservationEntry."Lot No." <> '';
        HasSerial := ReservationEntry."Serial No." <> '';
        HasPackage := ReservationEntry."Package No." <> '';
        if HasLot and HasSerial and HasPackage then
            exit(Enum::"Item Tracking Entry Type"::"Lot and Serial and Package No.");
        if HasLot and HasSerial then
            exit(Enum::"Item Tracking Entry Type"::"Lot and Serial No.");
        if HasLot and HasPackage then
            exit(Enum::"Item Tracking Entry Type"::"Lot and Package No.");
        if HasSerial and HasPackage then
            exit(Enum::"Item Tracking Entry Type"::"Serial and Package No.");
        if HasLot then
            exit(Enum::"Item Tracking Entry Type"::"Lot No.");
        if HasSerial then
            exit(Enum::"Item Tracking Entry Type"::"Serial No.");
        if HasPackage then
            exit(Enum::"Item Tracking Entry Type"::"Package No.");
        exit(Enum::"Item Tracking Entry Type"::None);
    end;

    local procedure ClearLineTracking(SalesLine: Record "Sales Line")
    var
        ReservationEntry: Record "Reservation Entry";
    begin
        ReservationEntry.SetRange("Source Type", Database::"Sales Line");
        ReservationEntry.SetRange("Source Subtype", SalesLine."Document Type".AsInteger());
        ReservationEntry.SetRange("Source ID", SalesLine."Document No.");
        ReservationEntry.SetRange("Source Ref. No.", SalesLine."Line No.");
        if not ReservationEntry.IsEmpty() then
            ReservationEntry.DeleteAll();
    end;

    /// <summary>
    /// Posting fails when the next number of the posted-invoice or
    /// posted-shipment series is already assigned to a record (typical after
    /// a company restore). When the upcoming number collides, the series is
    /// advanced past every used number so posting continues with the next
    /// free one; collision-free series are left completely untouched.
    /// </summary>
    local procedure EnsurePostingNumbersAvailable(var SalesHeader: Record "Sales Header")
    var
        HeaderModified: Boolean;
    begin
        if EnsureFreePostedInvoiceNo(SalesHeader) then
            HeaderModified := true;
        if EnsureFreePostedShipmentNo(SalesHeader) then
            HeaderModified := true;
        if HeaderModified then
            SalesHeader.Modify();
    end;

    local procedure EnsureFreePostedInvoiceNo(var SalesHeader: Record "Sales Header"): Boolean
    var
        SalesInvoiceHeader: Record "Sales Invoice Header";
        NoSeries: Codeunit "No. Series";
        CandidateNo: Code[20];
        Attempts: Integer;
    begin
        if (SalesHeader."Posting No." <> '') or (SalesHeader."Posting No. Series" = '') then
            exit(false);
        CandidateNo := NoSeries.PeekNextNo(SalesHeader."Posting No. Series", SalesHeader."Posting Date");
        if (CandidateNo = '') or (not SalesInvoiceHeader.Get(CandidateNo)) then
            exit(false);
        repeat
            Attempts += 1;
            if Attempts > 10000 then
                Error('No free posted invoice number was found in number series %1; update the series in Business Central.', SalesHeader."Posting No. Series");
            CandidateNo := NoSeries.GetNextNo(SalesHeader."Posting No. Series", SalesHeader."Posting Date");
        until not SalesInvoiceHeader.Get(CandidateNo);
        SalesHeader."Posting No." := CandidateNo;
        exit(true);
    end;

    local procedure EnsureFreePostedShipmentNo(var SalesHeader: Record "Sales Header"): Boolean
    var
        SalesShipmentHeader: Record "Sales Shipment Header";
        NoSeries: Codeunit "No. Series";
        CandidateNo: Code[20];
        Attempts: Integer;
    begin
        if (SalesHeader."Shipping No." <> '') or (SalesHeader."Shipping No. Series" = '') then
            exit(false);
        CandidateNo := NoSeries.PeekNextNo(SalesHeader."Shipping No. Series", SalesHeader."Posting Date");
        if (CandidateNo = '') or (not SalesShipmentHeader.Get(CandidateNo)) then
            exit(false);
        repeat
            Attempts += 1;
            if Attempts > 10000 then
                Error('No free posted shipment number was found in number series %1; update the series in Business Central.', SalesHeader."Shipping No. Series");
            CandidateNo := NoSeries.GetNextNo(SalesHeader."Shipping No. Series", SalesHeader."Posting Date");
        until not SalesShipmentHeader.Get(CandidateNo);
        SalesHeader."Shipping No." := CandidateNo;
        exit(true);
    end;

    local procedure DeleteExistingDraft(ExternalDocumentNumber: Code[35]; CustomerNumber: Code[20])
    var
        SalesHeader: Record "Sales Header";
    begin
        SalesHeader.SetRange("Document Type", SalesHeader."Document Type"::Order);
        SalesHeader.SetRange("External Document No.", ExternalDocumentNumber);
        SalesHeader.SetRange("Sell-to Customer No.", CustomerNumber);
        if SalesHeader.FindFirst() then begin
            // Deleting a draft that already carries posting numbers makes BC
            // insert empty "avoid gap in No. Series" posted documents that
            // copy the header fields. Blank the external reference first so
            // those fillers can never be mistaken for the posted POS sale.
            if (SalesHeader."Posting No." <> '') or (SalesHeader."Shipping No." <> '') then begin
                SalesHeader."External Document No." := '';
                SalesHeader.Modify();
            end;
            SalesHeader.Delete(true);
        end;
    end;

    local procedure FindPostedInvoice(ExternalDocumentNumber: Code[35]; CustomerNumber: Code[20]; var SalesInvoiceHeader: Record "Sales Invoice Header"): Boolean
    begin
        SalesInvoiceHeader.Reset();
        SalesInvoiceHeader.SetRange("External Document No.", ExternalDocumentNumber);
        SalesInvoiceHeader.SetRange("Sell-to Customer No.", CustomerNumber);
        if not SalesInvoiceHeader.FindSet() then
            exit(false);
        // Skip zero-amount gap-filler documents left behind by deleted
        // drafts; the posted POS sale always carries its amount.
        repeat
            SalesInvoiceHeader.CalcFields("Amount Including VAT");
            if SalesInvoiceHeader."Amount Including VAT" <> 0 then
                exit(true);
        until SalesInvoiceHeader.Next() = 0;
        exit(SalesInvoiceHeader.FindFirst());
    end;

    local procedure PostedInvoiceResponse(SalesInvoiceHeader: Record "Sales Invoice Header"): Text
    var
        Response: JsonObject;
        ResponseText: Text;
    begin
        Response.Add('success', true);
        Response.Add('id', Format(SalesInvoiceHeader.SystemId));
        Response.Add('number', SalesInvoiceHeader."No.");
        Response.Add('externalDocumentNumber', SalesInvoiceHeader."External Document No.");
        Response.WriteTo(ResponseText);
        exit(ResponseText);
    end;

    local procedure GetRequiredText(ObjectValue: JsonObject; PropertyName: Text): Text
    var
        Token: JsonToken;
        ValueText: Text;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            Error('Required POS sale property %1 is missing.', PropertyName);
        ValueText := Token.AsValue().AsText();
        if ValueText = '' then
            Error('Required POS sale property %1 is empty.', PropertyName);
        exit(ValueText);
    end;

    local procedure GetOptionalText(ObjectValue: JsonObject; PropertyName: Text): Text
    var
        Token: JsonToken;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            exit('');
        exit(Token.AsValue().AsText());
    end;

    local procedure GetRequiredDate(ObjectValue: JsonObject; PropertyName: Text): Date
    var
        Result: Date;
        ValueText: Text;
    begin
        ValueText := GetRequiredText(ObjectValue, PropertyName);
        if not Evaluate(Result, ValueText, 9) then
            Error('POS sale property %1 must be an ISO date.', PropertyName);
        exit(Result);
    end;

    local procedure GetRequiredDecimal(ObjectValue: JsonObject; PropertyName: Text): Decimal
    var
        Token: JsonToken;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            Error('Required POS sale property %1 is missing.', PropertyName);
        exit(Token.AsValue().AsDecimal());
    end;

    local procedure GetOptionalDecimal(ObjectValue: JsonObject; PropertyName: Text): Decimal
    var
        Token: JsonToken;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            exit(0);
        exit(Token.AsValue().AsDecimal());
    end;

    local procedure GetOptionalBoolean(ObjectValue: JsonObject; PropertyName: Text): Boolean
    var
        Token: JsonToken;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            exit(false);
        if Token.AsValue().IsNull() then
            exit(false);
        exit(Token.AsValue().AsBoolean());
    end;

    local procedure GetRequiredArray(ObjectValue: JsonObject; PropertyName: Text): JsonArray
    var
        Token: JsonToken;
    begin
        if not ObjectValue.Get(PropertyName, Token) then
            Error('Required POS sale property %1 is missing.', PropertyName);
        if not Token.IsArray() then
            Error('POS sale property %1 must be an array.', PropertyName);
        exit(Token.AsArray());
    end;
}
