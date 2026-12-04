<?php
$SUBVIEW = 1;
require_once(__DIR__.'/../../../loader.inc.php');
require_once(__DIR__.'/../../session.inc.php');

$configs = null;
// edit mode: existing assignment of a single app to a single group
$group = null; $assignment = null;
try {
	if(empty($_GET['id']) || !is_array($_GET['id']))
		throw new Exception('GET id[] missing');
	$ma = $db->selectManagedApp($_GET['id'][0]);
	if(!$ma) throw new NotFoundException();
	if(count($_GET['id']) === 1) {
		$configs = $ma->getConfigurations();
	}
	if(!empty($_GET['mobile_device_group_id'])) {
		if(count($_GET['id']) !== 1)
			throw new Exception('Only one app can be edited at once');
		$group = $cl->getMobileDeviceGroup($_GET['mobile_device_group_id']);
		foreach($db->selectAllManagedAppByMobileDeviceGroupId($group->id) as $a) {
			if($a->id == $ma->id) $assignment = $a;
		}
		if(!$assignment) throw new NotFoundException();
	}
} catch(PermissionException $e) {
	http_response_code(403);
	die(LANG('permission_denied'));
} catch(NotFoundException $e) {
	http_response_code(404);
	die(LANG('not_found'));
} catch(Exception $e) {
	http_response_code(500);
	die($e->getMessage());
}
?>

<input type='hidden' name='ids' value='<?php echo htmlspecialchars(implode(',',$_GET['id'])); ?>'></input>
<table class='fullwidth aligned'>
	<?php if($assignment) { ?>
	<tr>
		<th><?php echo LANG('group'); ?></th>
		<td>
			<input type='hidden' name='edit_mobile_device_group_id' value='<?php echo htmlspecialchars($group->id,ENT_QUOTES); ?>'></input>
			<?php echo htmlspecialchars($group->name); ?>
		</td>
	</tr>
	<tr>
		<th><?php echo LANG('app'); ?></th>
		<td><?php echo htmlspecialchars($ma->name); ?></td>
	</tr>
	<?php } else { ?>
	<tr>
		<th><?php echo LANG('groups'); ?></th>
		<td>
			<select name='mobile_device_group_id' class='fullwidth' size='5' multiple='true' autofocus='true'>
				<?php Html::buildGroupOptions($cl, new Models\MobileDeviceGroup()); ?>
			</select>
		</td>
	</tr>
	<?php } ?>
	<tr>
		<th><?php echo LANG('options'); ?></th>
		<td>
			<?php if($ma->type == Models\ManagedApp::TYPE_IOS) { ?>
				<label><input type='checkbox' name='removable' <?php if(!$assignment || $assignment->removable) echo "checked='true'"; ?>></input><?php echo LANG('removable'); ?></label>
				<br>
				<label><input type='checkbox' name='disable_cloud_backup' <?php if($assignment && $assignment->disable_cloud_backup) echo "checked='true'"; ?>></input><?php echo LANG('disable_cloud_backup'); ?></label>
				<br>
				<label><input type='checkbox' name='remove_on_mdm_remove' <?php if(!$assignment || $assignment->remove_on_mdm_remove) echo "checked='true'"; ?>></input><?php echo LANG('remove_when_leaving_mdm'); ?></label>
			<?php } elseif($ma->type == Models\ManagedApp::TYPE_ANDROID) { ?>
				<select name='install_type' class='fullwidth'>
					<?php foreach(Models\ManagedApp::ANDROID_INSTALL_TYPES as $key => $title) { ?>
						<option value='<?php echo htmlspecialchars($key,ENT_QUOTES); ?>' <?php if($assignment && $assignment->install_type === $key) echo "selected='true'"; ?>><?php echo LANG($title); ?></option>
					<?php } ?>
				</select>
			<?php } ?>
		</td>
	</tr>
	<?php if($ma->type == Models\ManagedApp::TYPE_ANDROID) { ?>
		<tr>
			<th><?php echo LANG('delegated_scopes'); ?></th>
			<td>
				<?php foreach(Models\ManagedApp::ANDROID_DELEGATED_SCOPES as $scope => $name) { ?>
					<label class='block'><input type='checkbox' name='delegated_scopes[]' value='<?php echo htmlspecialchars($scope,ENT_QUOTES); ?>' <?php if($assignment && in_array($scope, explode("\n", $assignment->delegated_scopes ?? ''))) echo "checked='true'"; ?>><?php echo LANG($name); ?></label>
				<?php } ?>
			</td>
		</tr>
	<?php } ?>
	<?php if($configs) { ?>
	<tr>
		<th><?php echo LANG('app_config'); ?></th>
		<td>
			<select name='managed_app_config_id' class='fullwidth'>
				<option value=''>-</option>
				<?php foreach($configs as $cId => $cName) { ?>
					<option value='<?php echo htmlspecialchars($cId,ENT_QUOTES); ?>' <?php if($assignment && strval($assignment->config_id) === strval($cId)) echo "selected='true'"; ?>><?php echo htmlspecialchars($cName); ?></option>
				<?php } ?>
			</select>
		</td>
	</tr>
	<?php } ?>
	<tr>
		<th><?php echo LANG('app_config_json'); ?></th>
		<td class='fileinputwithbutton'>
			<textarea name='managed_app_config_json' class='fullwidth' placeholder='<?php echo LANG('optional_hint'); ?>'><?php if($assignment) echo htmlspecialchars($assignment->config ?? ''); ?></textarea>
			<button name='edit_app_config_table' class='small' title='<?php echo LANG('edit_as_table'); ?>'><img src='img/list.dyn.svg'></button>
		</td>
	</tr>
</table>

<div class='controls right'>
	<button class='dialogClose'><img src='img/close.dyn.svg'>&nbsp;<?php echo LANG('close'); ?></button>
	<button class='primary' name='assign'><img src='img/send.white.svg'>&nbsp;<?php echo $assignment ? LANG('save') : LANG('add'); ?></button>
</div>
