table 50600 "BreMac POS Post Guard"
{
    Caption = 'BreMac POS Posting Guard';
    DataClassification = CustomerContent;

    fields
    {
        field(1; "Posting Key"; Code[50])
        {
            Caption = 'Posting Key';
        }
        field(2; "External Document No."; Code[35])
        {
            Caption = 'External Document No.';
        }
        field(3; "Customer No."; Code[20])
        {
            Caption = 'Customer No.';
        }
        field(4; Completed; Boolean)
        {
            Caption = 'Completed';
        }
        field(5; "Posted Invoice No."; Code[20])
        {
            Caption = 'Posted Invoice No.';
        }
        field(6; "Payload Hash"; Text[64])
        {
            Caption = 'Payload Hash';
        }
    }

    keys
    {
        key(PK; "Posting Key")
        {
            Clustered = true;
        }
        key(ExternalDocument; "External Document No.")
        {
            Unique = true;
        }
    }
}
