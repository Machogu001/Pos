<script>
$(function () {
    var forms = '#user_add_form, #user_edit_form';
    $(forms).on('ifChecked', 'input[name="access_all_locations"]', function () {
        $(this).closest('form').find('input[name="location_permissions[]"]').iCheck('uncheck');
    });
    $(forms).on('ifChecked', 'input[name="location_permissions[]"]', function () {
        $(this).closest('form').find('input[name="access_all_locations"]').iCheck('uncheck');
    });
});
</script>
