<?php
$SUBVIEW = 1;
require_once(__DIR__.'/../../../loader.inc.php');
require_once(__DIR__.'/../../session.inc.php');

$computerPolicies = null;
$domainUserPolicies = null;
try {
	if(!empty($_GET['domain_user_id']) && empty($_GET['computer_id']))
		throw new InvalidRequestException(LANG('target_computer_required'));

	if((!empty($_GET['computer_id']) && is_array($_GET['computer_id']))) {
		$computer = $cl->getComputer($_GET['computer_id'][0]);
		if(!$computer) throw new NotFoundException();
		$rpc = new RecursivePolicyCompiler($db);
		$computerPolicies = $rpc->getPoliciesForComputer($computer, false);

		if((!empty($_GET['domain_user_id']) && is_array($_GET['domain_user_id']))) {
			$domainUser = $cl->getDomainUser($_GET['domain_user_id'][0]);
			if(!$domainUser) throw new NotFoundException();
			$domainUserPolicies = $rpc->getPoliciesForDomainUserOnComputer($domainUser, $computer, false);
		}
	}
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

function getAllPolicyByParentPolicyDefinitionAndPolicyDefinitionGroupAndClass($parentPolicyDefinitionId, $groupId, $classMask) {
	global $computerPolicies, $domainUserPolicies;
	$policies = [];
	foreach($classMask==Models\PolicyDefinition::CLASS_USER ? $domainUserPolicies : $computerPolicies as $id => $policy) {
		if($policy instanceof Models\PolicyObjectCustomItem) continue;
		if($policy->parent_policy_definition_id == $parentPolicyDefinitionId
		&& $policy->policy_definition_group_id == $groupId)
			$policies[$id] = $policy;
	}
	return $policies;
}
function getCustomItemsTable($policies) {
	$html = '';
	foreach($policies as $item) {
		if(!$item instanceof Models\PolicyObjectCustomItem) continue;
		$html .= "<tr>";
		$html .= "<td>".htmlspecialchars($item->type)."</td>";
		$html .= "<td>".htmlspecialchars($item->path)."</td>";
		$html .= "<td>".htmlspecialchars($item->key)."</td>";
		$html .= "<td>".htmlspecialchars($item->value)
			.(!empty($item->incompatible) ? " <img src='img/warning.dyn.svg' title='".LANG('incompatible')."'>" : "")
			."</td>";
		$html .= "<td><i>".htmlspecialchars($item->name)."</i></td>";
		$html .= "</tr>";
	}
	if(!$html) return '';
	return "<h4>".LANG('custom_policies')."</h4>"
		."<table class='list fullwidth margintop'>"
		."<thead><tr>"
		."<th>".LANG('type')."</th>"
		."<th>".LANG('path')."</th>"
		."<th>".LANG('key')."</th>"
		."<th>".LANG('value')."</th>"
		."<th>".LANG('policy_object')."</th>"
		."</tr></thead>"
		."<tbody>".$html."</tbody>"
		."</table>";
}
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
	$policies = getAllPolicyByParentPolicyDefinitionAndPolicyDefinitionGroupAndClass(null, $group_id, $classMask, true);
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
		$subPolicies = getAllPolicyByParentPolicyDefinitionAndPolicyDefinitionGroupAndClass($pd->id, $group_id, $classMask, true);

		$html .= "<tr class='".($subPolicies?'nobottom':'')."'>";
		$html .= "	<th class='subbuttons wrap'>".htmlspecialchars($pd->display_name)."</th>";
		$html .= "	<td>".getPolicyValue($pd)."</td>";
		$html .= "	<td><i>".htmlspecialchars($pd->name)."</i></td>";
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
?>

<?php if($computerPolicies !== null || $domainUserPolicies !== null) {
	$translations = $db->selectAllPolicyTranslationByLanguage(LanguageController::getSingleton()->getCurrentLangCode());
?>

	<?php if($computer ?? null) { ?>
		<h3><?php echo htmlspecialchars($computer->hostname); ?></h3>
		<?php $content = getContents(null, Models\PolicyDefinition::CLASS_MACHINE); ?>
		<?php $customContent = getCustomItemsTable($computerPolicies); ?>
		<?php if(empty($content) && empty($customContent)) { ?>
			<div class='alert info'><?php echo LANG('no_policies_defined'); ?></div>
		<?php } else { ?>
			<ul class='tree machine'>
				<?php echo $content; ?>
			</ul>
			<?php echo $customContent; ?>
		<?php } ?>
	<?php } ?>

	<?php if($domainUser ?? null) { ?>
		<h3><?php echo htmlspecialchars($domainUser->displayNameWithUsername()); ?></h3>
		<?php $content = getContents(null, Models\PolicyDefinition::CLASS_USER); ?>
		<?php $customContent = getCustomItemsTable($domainUserPolicies); ?>
		<?php if(empty($content) && empty($customContent)) { ?>
			<div class='alert info'><?php echo LANG('no_policies_defined'); ?></div>
		<?php } else { ?>
			<ul class='tree user'>
				<?php echo $content; ?>
			</ul>
			<?php echo $customContent; ?>
		<?php } ?>
	<?php } ?>

<?php } else { ?>

<div class='dialogStretch'>

	<div class='details-abreast'>
		<div class='fillHeight computerSelection'>
			<?php $SINGLE_SELECTION=1; require(__DIR__.'/../partial/computer-selection.php'); ?>
		</div>
		<div class='fillHeight domainUserSelection'>
			<?php $SINGLE_SELECTION=1; require(__DIR__.'/../partial/domain-user-selection.php'); ?>
		</div>
	</div>

	<div class='controls right'>
		<button class='dialogClose'><img src='img/close.dyn.svg'>&nbsp;<?php echo LANG('close'); ?></button>
		<button class='primary' name='generate'><img src='img/send.white.svg'>&nbsp;<?php echo LANG('generate'); ?></button>
	</div>

</div>

<?php } ?>
