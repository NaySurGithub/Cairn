<?php

declare(strict_types=1);

use pocketmine\network\mcpe\convert\BlockStateDictionary;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . "/vendor/autoload.php";

$backend = $argv[1] ?? "";
if($backend === "" || is_numeric($backend) || !extension_loaded("encoding")){
	fwrite(STDERR, "Usage: php scripts/altay-palette.php <backend-name> (requires ext-encoding)\n");
	exit(1);
}
$data = dirname(__DIR__) . "/vendor/altayofficial/bedrock-data/";
$info = json_decode(file_get_contents($data . "protocol_info.json"), true, flags: JSON_THROW_ON_ERROR);
$protocol = $info["version"]["protocol_version"];
if($protocol !== ProtocolInfo::CURRENT_PROTOCOL){
	throw new RuntimeException("Installed block data and protocol versions differ");
}
$dictionary = BlockStateDictionary::loadFromString(
	file_get_contents($data . "block_palette.nbt"),
	file_get_contents($data . "block_state_meta_map.json")
);
$known = [
	"minecraft:air" => "air",
	"minecraft:bedrock" => "solid",
	"minecraft:stone" => "solid",
	"minecraft:cobblestone" => "solid",
	"minecraft:deepslate" => "solid",
	"minecraft:cobbled_deepslate" => "solid",
	"minecraft:dirt" => "solid",
	"minecraft:grass_block" => "solid",
	"minecraft:gravel" => "solid",
	"minecraft:sand" => "solid",
	"minecraft:oak_planks" => "solid",
	"minecraft:glass" => "solid",
	"minecraft:ice" => "slippery",
	"minecraft:packed_ice" => "slippery",
	"minecraft:blue_ice" => "slippery",
	"minecraft:hay_block" => "cushion",
	"minecraft:slime" => "bounce",
	"minecraft:water" => "liquid",
	"minecraft:flowing_water" => "liquid",
	"minecraft:lava" => "liquid",
	"minecraft:flowing_lava" => "liquid",
	"minecraft:ladder" => "climbable",
	"minecraft:vine" => "climbable",
	"minecraft:web" => "climbable",
	"minecraft:scaffolding" => "climbable"
];
$blocks = [];
foreach($dictionary->getStates() as $id => $state){
	$geometry = $known[$state->getStateName()] ?? null;
	if($geometry !== null){
		$blocks[$id] = $geometry;
	}
}
ksort($blocks, SORT_NUMERIC);
echo Yaml::dump([$backend => ["protocol" => $protocol, "hashed" => true, "blocks" => $blocks]], 4);
