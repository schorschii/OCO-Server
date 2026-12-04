<?php
$SUBVIEW = 1;
require_once(__DIR__.'/../../../loader.inc.php');
require_once(__DIR__.'/../../session.inc.php');

// "dictionary" (key-value pairs) or "array" (values only)
$isArray = (($_GET['mode'] ?? '') === 'array');

$valueTypes = [
	'string'     => LANG('type_string'),
	'integer'    => LANG('type_integer'),
	'real'       => LANG('type_real'),
	'boolean'    => LANG('type_boolean'),
	'array'      => LANG('type_array'),
	'dictionary' => LANG('type_dictionary'),
];
?>

<template class='appConfigRowTemplate'>
	<tr>
		<?php if(!$isArray) { ?>
		<td>
			<input type='text' name='key' class='fullwidth' autocomplete='off'></input>
		</td>
		<?php } ?>
		<td>
			<select name='type' class='fullwidth'>
				<?php foreach($valueTypes as $key => $title) { ?>
					<option value='<?php echo htmlspecialchars($key,ENT_QUOTES); ?>'><?php echo htmlspecialchars($title); ?></option>
				<?php } ?>
			</select>
		</td>
		<td>
			<div class='dualInput'>
				<input type='text' name='value' class='fullwidth' autocomplete='off'></input>
				<select name='value_boolean' class='fullwidth' style='display:none'>
					<option value='true'>true</option>
					<option value='false'>false</option>
				</select>
				<button name='edit_nested' class='small' title='<?php echo LANG('edit_as_table'); ?>' style='display:none'><img src='img/list.dyn.svg'></button>
			</div>
		</td>
		<td>
			<button name='remove_row' class='small' title='<?php echo LANG('remove'); ?>'><img src='img/delete.dyn.svg'></button>
		</td>
	</tr>
</template>

<div class='dialogStretch'>
	<div style='overflow-y:auto'>
		<table class='fullwidth aligned'>
			<thead>
				<tr>
					<?php if(!$isArray) { ?>
					<th style='width:35%'><?php echo LANG('key'); ?></th>
					<?php } ?>
					<th style='width:20%'><?php echo LANG('value_type'); ?></th>
					<th><?php echo LANG('value'); ?></th>
					<th style='width:1%'></th>
				</tr>
			</thead>
			<tbody class='appConfigRows'>
			</tbody>
		</table>
		<button name='add_row' class='small'><img src='img/add.dyn.svg'>&nbsp;<?php echo LANG('add'); ?></button>
	</div>

	<div class='controls right'>
		<button class='dialogClose'><img src='img/close.dyn.svg'>&nbsp;<?php echo LANG('close'); ?></button>
		<button class='primary' name='apply'><img src='img/send.white.svg'>&nbsp;<?php echo LANG('apply'); ?></button>
	</div>
</div>
