<?php
$SUBVIEW = 1;
require_once(__DIR__.'/../../../loader.inc.php');
require_once(__DIR__.'/../../session.inc.php');

try {
	$policyObject = $cl->getPolicyObject($_GET['id'] ?? -1);
} catch(PermissionException $e) {
	http_response_code(403);
	die(LANG('permission_denied'));
} catch(NotFoundException $e) {
	http_response_code(404);
	die(LANG('not_found'));
} catch(InvalidRequestException $e) {
	http_response_code(400);
	die($e->getMessage());
} catch(Exception $e) {
	http_response_code(500);
	die($e->getMessage());
}

$translations = $db->selectAllPolicyTranslationByLanguage(LanguageController::getSingleton()->getCurrentLangCode());
function translatePolicy($name) {
	global $translations;
	if(isset($translations[$name]))
		return $translations[$name];
	else
		return LANG($name);
}
function getContents($group_id, $classMask) {
	global $db, $policyObject;
	$html = '';

	// get sub groups/categories
	$groups = $db->selectAllPolicyDefinitionGroupByParentPolicyDefinitionGroup($group_id);
	foreach($groups as $group) {
		$group->display_name = translatePolicy($group->display_name);
		$group->description = translatePolicy($group->description);
	}
	usort($groups, function($a, $b){ return $a->display_name <=> $b->display_name; });
	foreach($groups as $pdg) {
		$subGroups = getContents($pdg->id, $classMask);
		if(!$subGroups) continue;
		$html .= "<li>";
		$html .= "<h3>".htmlspecialchars(translatePolicy($pdg->display_name))."</h3>";
		$html .= "<ul class='subtree'>".$subGroups."</ul>";
		$html .= "</li>\n";
	}

	// get policies of this group/category
	$policies = $db->selectAllPolicyByPolicyObjectAndParentPolicyDefinitionAndPolicyDefinitionGroupAndClass($policyObject->id, null, $group_id, $classMask, true);
	// if there are no polcies in here, return empty string
	if(!$policies) return $html;

	// sort by translated strings
	foreach($policies as $policy) {
		$policy->display_name = translatePolicy($policy->display_name);
		$policy->description = translatePolicy($policy->description);
	}
	usort($policies, function($a, $b){ return $a->display_name <=> $b->display_name; });

	// build policy table
	$html .= "<table class='list fullwidth margintop'>";
	$html .= "<tbody>";
	foreach($policies as $pd) {
		$subPolicies = $db->selectAllPolicyByPolicyObjectAndParentPolicyDefinitionAndPolicyDefinitionGroupAndClass($policyObject->id, $pd->id, $group_id, $classMask, true);

		$html .= "<tr class='".($subPolicies?'nobottom':'')."'>";
		$html .= "	<th class='subbuttons wrap'>".htmlspecialchars($pd->display_name)."</th>";
		$html .= "	<td>".getPolicyValue($pd)."</td>";
		$html .= "</tr>";

		if($subPolicies) {
			$html .= "<tr><td colspan='999'>";
			$html .= "<table class='list fullwidth'>";
			foreach($subPolicies as $subPolicy) {
				$subPolicyDisplayName = translatePolicy($subPolicy->display_name);
				if(empty(trim($subPolicyDisplayName))) $subPolicyDisplayName = $pd->display_name;
				$html .= "<tr>";
				$html .= "<th>".htmlspecialchars($subPolicyDisplayName)."</th>";
				$html .= "<td>".getPolicyValue($subPolicy)."</td>";
				$html .= "</tr>";
			}
			$html .= "</table>";
			$html .= "</td></tr>";
		}
	}
	$html .= "</tbody>";
	$html .= "</table>";
	return $html;
}
function getPolicyValue($pd) {
	$html = '';
	if($pd->options == 'TEXT'
	|| $pd->options == 'TEXT-MULTILINE'
	|| substr($pd->options, 0, 3) == 'INT') {
		$html = nl2br(htmlspecialchars($pd->value??'',ENT_QUOTES));
	} elseif($pd->options == 'DICT' || $pd->options == 'LIST') {
		$html = Html::dictTable(json_decode($pd->value, true), [], true);
	} elseif($options = json_decode($pd->options, true)) {
		foreach($options as $option => $value) {
			// convert bool
			if(($pd->value === 'true' || $pd->value === 'false')
			&& in_array($pd->value==='true', $options ?? [], true))
				$pd->value = $pd->value==='true';
			// show display name
			if($pd->value!==null && $value==$pd->value)
				$html = LANG(translatePolicy($option));
		}
	} else {
		return '';
	}
	return $html.(!empty($pd->incompatible) ? " <img src='img/warning.dyn.svg' title='".LANG('incompatible')."'>" : "");
}
function getCustomItemsTable($items) {
	if(!$items) return '';
	$html = "<h3>".LANG('custom_policies')."</h3>";
	$html .= "<table class='list fullwidth margintop'>";
	$html .= "<thead><tr><th>".LANG('type')."</th><th>".LANG('path')."</th><th>".LANG('key')."</th><th>".LANG('value')."</th></tr></thead>";
	$html .= "<tbody>";
	foreach($items as $item) {
		$html .= "<tr>";
		$html .= "<td>".htmlspecialchars($item->type)."</td>";
		$html .= "<td>".htmlspecialchars($item->path)."</td>";
		$html .= "<td>".htmlspecialchars($item->key)."</td>";
		$html .= "<td>".htmlspecialchars($item->value)
			.(!empty($item->incompatible) ? " <img src='img/warning.dyn.svg' title='".LANG('incompatible')."'>" : "")
			."</td>";
		$html .= "</tr>";
	}
	$html .= "</tbody>";
	$html .= "</table>";
	return $html;
}
?>

<h2>Computer</h2>
<?php $content = getContents(null, Models\PolicyDefinition::CLASS_MACHINE); ?>
<?php $customContent = getCustomItemsTable($db->selectAllPolicyObjectCustomItemByPolicyObject($policyObject->id, Models\PolicyDefinition::CLASS_MACHINE)); ?>
<?php if(empty($content) && empty($customContent)) { ?>
	<div class='alert info'><?php echo LANG('no_policies_defined'); ?></div>
<?php } else { ?>
	<ul class='tree machine'>
		<?php echo $content; ?>
	</ul>
	<?php echo $customContent; ?>
<?php } ?>

<h2>Benutzer</h2>
<?php $content = getContents(null, Models\PolicyDefinition::CLASS_USER); ?>
<?php $customContent = getCustomItemsTable($db->selectAllPolicyObjectCustomItemByPolicyObject($policyObject->id, Models\PolicyDefinition::CLASS_USER)); ?>
<?php if(empty($content) && empty($customContent)) { ?>
	<div class='alert info'><?php echo LANG('no_policies_defined'); ?></div>
<?php } else { ?>
	<ul class='tree user'>
		<?php echo $content; ?>
	</ul>
	<?php echo $customContent; ?>
<?php } ?>
