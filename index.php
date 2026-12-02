

<!DOCTYPE html>
<html>
<head>

	<?php require('head.inc.php'); ?>
	<title>OCO - Open Source Endpoint Management & Software Deployment</title>

</head>
<body>

	<?php require('top.inc.php'); ?>

	<div id="maincontent">
		<div id="body">

			<div class="actionmenu">
				<a href="https://github.com/schorschii/OCO-Server/releases">Download Server</a>
				<a href="https://github.com/schorschii/OCO-Server/blob/master/docs/README.md">Documentation & Installation Guide</a>
				<a href="https://github.com/schorschii/OCO-Agent/releases">Download Agent</a>
			</div>

			<div class="testimonial">
				<div>
				The Open Computer Orchestration (OCO) project enables IT administrators to centrally manage Linux, macOS and Windows machines plus Android and iOS (Mobile Device Management / Enterprise Mobility Management) using a comfortable web interface.
				</div>
				<a href="img/computers.png" class="gallery"><img src="img/computers.png" alt="OCO computer list"></a>
			</div>

			<div class="testimonial">
				<a href="img/package.png" class="gallery"><img src="img/package.png" alt="OCO package detail view"></a>
				<div>
				It provides software deployment features, a user-computer logon overview, policy management, lists software packages installed on each computer ("recognised software/apps") and features a fine-grained permission/role system. Operating system installation can be automated too.
				</div>
			</div>

			<div class="testimonial">
				<div>
				This allows you to roll out any new software or updates (patch management) - just create an OCO package and distribute it to your clients. You can track progress and view the results (exit code and command output) of every software job. Custom reports let you to get even more out of your data.
				</div>
				<a href="img/deployment.png" class="gallery"><img src="img/deployment.png" alt="OCO deployment assistant"></a>
			</div>

			<div class="testimonial">
				<a href="img/jobs.png" class="gallery"><img src="img/jobs.png" alt="OCO job list"></a>
				<div>
					<p>
						As a free alternative to proprietary endpoint management solutions like Microsoft Intune, ManageEngine Endpoint Central and similar products, the self hosted (on premise) approach and open source code base ensures transparency and digital sovereign operation without vendor lock-in. Use the power of Open Source and adaptability through open standards - clone the <a href="https://github.com/schorschii/oco-server">GitHub repo</a> and set up your own OCO server today or <a href="cloud.php">request a free trial</a> for a cloud-hosted instance.
					</p>
					<p style='display:none'>
						Unlike proprietary solutions such as Ivanti Endpoint Manager, Matrix42 or baramundi Management Suite, OCO allows you inspection of the source code and therefore full control over your infrastructure and data, without dependency on a single vendor's cloud.
					</p>
					<p>
						Feedback and contributions and are highly appreciated - if you want to improve OCO, e.g. by translating into your native language, don't hesitate to create a pull request on the <a href="https://github.com/schorschii/oco-server">GitHub repo</a>.
					</p>
					<p>
						If you need help setting up or integrating OCO into your environment, or if you like to commission a new feature development, you can get commercial service and support directly from the vendor. If you like, <a href="https://georg-sieber.de/impressum">get in touch</a> for an offer.
					</p>
				</div>
			</div>

			<div class="testimonial">
				<div>
				Several <a href="https://github.com/schorschii/OCO-Server-Extensions">extensions</a> allow you to manage scheduled power-on via Wake On Lan (WOL) and shutdown of kiosk PCs, automatic package creation, to automate the complete PC installation workflow and more. The system is highly customziable by using the JSON-RPC API.
				</div>
				<a href="img/oco-schematic.png" class="gallery"><img src="img/oco-schematic.png" alt="OCO extensions"></a>
			</div>

		</div>
	</div>

	<?php require('foot.inc.php'); ?>

</body>
</html>
