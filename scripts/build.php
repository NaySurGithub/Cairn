<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$target = $argv[1] ?? "";
if($target !== "altay" && $target !== "aquarelay"){
	fwrite(STDERR, "Usage: php -d phar.readonly=0 scripts/build.php <altay|aquarelay> [output.phar]\n");
	exit(1);
}
$relay = $target === "aquarelay";
$output = $argv[2] ?? $root . "/build/Cairn-" . $target . ".phar";
if(!is_dir(dirname($output))){
	mkdir(dirname($output), 0755, true);
}
$temporary = dirname($output) . "/.cairn-" . bin2hex(random_bytes(6)) . ".phar";
try{
	$phar = new Phar($temporary);
	$phar->startBuffering();
	$phar->setStub("<?php __HALT_COMPILER();");
	$phar->addFile($relay ? $root . "/src/platform/aquarelay/plugin.yml" : $root . "/plugin.yml", "plugin.yml");
	$phar->addFile($root . "/resources/config.yml", "resources/config.yml");
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . "/src", FilesystemIterator::SKIP_DOTS));
	foreach($iterator as $file){
		if(!$file->isFile() || $file->getExtension() !== "php"){
			continue;
		}
		$relative = substr($file->getPathname(), strlen($root . "/src/"));
		if($relay){
			if(str_starts_with($relative, "platform/altay/") || str_starts_with($relative, "plugin/listener/") ||
				in_array($relative, ["Cairn.php", "network/TransactionTask.php", "player/SessionManager.php", "player/ViolationHandler.php",
					"plugin/CairnCommand.php", "plugin/Chat.php"], true)){
				continue;
			}
		}elseif(str_starts_with($relative, "platform/aquarelay/")){
			continue;
		}
		$phar->addFile($file->getPathname(), ($relay ? "src/cairn/" : "src/") . $relative);
	}
	$phar->stopBuffering();
	unset($phar);
	rename($temporary, $output);
	echo $output . PHP_EOL;
}finally{
	if(is_file($temporary)){
		unlink($temporary);
	}
}
