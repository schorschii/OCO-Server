<?php

class DeploymentRulePermissionException extends PermissionException {

	// Exception which is thrown if a change would make a deployment rule create jobs
	// for computers or packages the current user is not allowed to deploy.
	// In contrast to PermissionException, the message is meant to be shown to the user
	// as it names the conflicting deployment rule and object.

}
