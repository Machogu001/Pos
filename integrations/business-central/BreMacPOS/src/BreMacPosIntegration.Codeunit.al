codeunit 50601 "BreMac POS Integration"
{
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
