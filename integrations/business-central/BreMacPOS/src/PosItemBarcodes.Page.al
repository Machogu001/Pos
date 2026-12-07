page 50609 "BreMac POS Item Barcodes"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posItemBarcode';
    EntitySetName = 'posItemBarcodes';
    SourceTable = Item;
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
            repeater(Items)
            {
                field(id; Rec.SystemId) { Caption = 'Id'; }
                field(number; Rec."No.") { Caption = 'Number'; }
                field(barCodeNo; BarCodeNo) { Caption = 'Bar Code No'; }
            }
        }
    }

    trigger OnOpenPage()
    var
        ItemRef: RecordRef;
        BarcodeField: FieldRef;
    begin
        ItemRef.Open(Database::Item);
        if not ItemRef.FieldExist(50190) then
            Error('Item field 50190 Bar Code No is missing. Install the ALProject3 extension before enabling barcode sync.');
        BarcodeField := ItemRef.Field(50190);
        if (BarcodeField.Name <> 'Bar Code No') or (BarcodeField.Type <> FieldType::Code) or (BarcodeField.Length <> 100) then
            Error('Item field 50190 is not Bar Code No (Code[100]). Check the ALProject3 extension.');
        ItemRef.Close();
    end;

    trigger OnAfterGetRecord()
    var
        ItemRef: RecordRef;
        BarcodeField: FieldRef;
    begin
        ItemRef.GetTable(Rec);
        BarcodeField := ItemRef.Field(50190);
        BarCodeNo := Format(BarcodeField.Value);
    end;

    var
        BarCodeNo: Text[100];
}
