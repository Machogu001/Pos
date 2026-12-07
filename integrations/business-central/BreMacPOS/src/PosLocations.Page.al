page 50607 "BreMac POS Locations"
{
    PageType = API;
    APIPublisher = 'bremac';
    APIGroup = 'pos';
    APIVersion = 'v1.0';
    EntityName = 'posLocation';
    EntitySetName = 'posLocations';
    SourceTable = Location;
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
            repeater(Locations)
            {
                field(id; Rec.SystemId) { Caption = 'Id'; }
                field(code; Rec.Code) { Caption = 'Code'; }
                field(name; Rec.Name) { Caption = 'Name'; }
                field(branchCode; BranchCode) { Caption = 'Default Branch Dimension'; }
            }
        }
    }

    trigger OnAfterGetRecord()
    var
        Integration: Codeunit "BreMac POS Sales Integration";
    begin
        BranchCode := Integration.GetLocationBranchDimension(Rec.Code);
    end;

    var
        BranchCode: Code[20];
}
