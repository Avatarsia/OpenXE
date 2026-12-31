<script>
    $(document).ready(function () {
        $('#linkspopup').dialog({
            modal: true,
            autoOpen: false,
            width: Math.min(700, window.innerWidth - 24),
            minWidth: 260,
            title: '{|Links Editieren|}',
            buttons: {
                '{|SPEICHERN|}': function () {
                    $(this).find('form').submit();
                },
                '{|ABBRECHEN|}': function () {
                    $(this).dialog('close');
                }
            },
            close: function (event, ui) {}
        });
    });

    function editlinks() {
        $('#linkspopup').dialog('open');
    }
</script>
<div id="linkspopup">
	<form method="POST">
		<table>
			<tr>
				<td><b>{|Name|}</b></td>
				<td><b>{|Link|}</b></td>
				<td><b>{|nicht in neuem Tab|}</b></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname1" value="[LINKNAME1]"/></td>
				<td><input type="text" size="50" name="linklink1" value="[LINKLINK1]"/></td>
				<td><input type="checkbox" value="1" name="linkintern1" [LINKINTERN1]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname2" value="[LINKNAME2]"/></td>
				<td><input type="text" size="50" name="linklink2" value="[LINKLINK2]"/></td>
				<td><input type="checkbox" value="1" name="linkintern2" [LINKINTERN2]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname3" value="[LINKNAME3]"/></td>
				<td><input type="text" size="50" name="linklink3" value="[LINKLINK3]"/></td>
				<td><input type="checkbox" value="1" name="linkintern3" [LINKINTERN3]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname4" value="[LINKNAME4]"/></td>
				<td><input type="text" size="50" name="linklink4" value="[LINKLINK4]"/></td>
				<td><input type="checkbox" value="1" name="linkintern4" [LINKINTERN4]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname5" value="[LINKNAME5]"/></td>
				<td><input type="text" size="50" name="linklink5" value="[LINKLINK5]"/></td>
				<td><input type="checkbox" value="1" name="linkintern5" [LINKINTERN5]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname6" value="[LINKNAME6]"/></td>
				<td><input type="text" size="50" name="linklink6" value="[LINKLINK6]"/></td>
				<td><input type="checkbox" value="1" name="linkintern6" [LINKINTERN6]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname7" value="[LINKNAME7]"/></td>
				<td><input type="text" size="50" name="linklink7" value="[LINKLINK7]"/></td>
				<td><input type="checkbox" value="1" name="linkintern7" [LINKINTERN7]/></td>
			</tr>
			<tr>
				<td><input type="text" name="linkname8" value="[LINKNAME8]"/></td>
				<td><input type="text" size="50" name="linklink8" value="[LINKLINK8]"/></td>
				<td><input type="checkbox" value="1" name="linkintern8" [LINKINTERN8]/></td>
			</tr>
		</table>
		<input type="hidden" name="savelinks" value="1"/>
	</form>
</div>
