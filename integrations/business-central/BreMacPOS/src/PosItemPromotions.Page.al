page 50601 "BreMac POS Item Promotions"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posItemPromotion';
    EntitySetName = 'posItemPromotions';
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
                field(allowBonus; AllowBonus) { Caption = 'Allow Bonus'; }
                field(gift; Gift) { Caption = 'Gift'; }
            }
        }
    }

    trigger OnOpenPage()
    var
        ItemRef: RecordRef;
        BonusField: FieldRef;
        GiftField: FieldRef;
    begin
        ItemRef.Open(Database::Item);
        if not ItemRef.FieldExist(50109) or not ItemRef.FieldExist(50113) then
            Error('BC Item bonus and gift fields are unavailable. Install the supported item promotion extension.');
        BonusField := ItemRef.Field(50109);
        GiftField := ItemRef.Field(50113);
        if (BonusField.Name <> 'Allow Bonus') or (BonusField.Type <> FieldType::Boolean) or
           (GiftField.Name <> 'Gift') or (GiftField.Type <> FieldType::Boolean)
        then
            Error('BC Item bonus or gift fields do not match the supported item promotion extension.');
        ItemRef.Close();
    end;

    trigger OnAfterGetRecord()
    var
        ItemRef: RecordRef;
        BonusField: FieldRef;
        GiftField: FieldRef;
    begin
        ItemRef.GetTable(Rec);
        BonusField := ItemRef.Field(50109);
        GiftField := ItemRef.Field(50113);
        AllowBonus := BonusField.Value;
        Gift := GiftField.Value;
    end;

    var
        AllowBonus: Boolean;
        Gift: Boolean;
}
