<?php

declare(strict_types=1);

namespace cairn\platform\aquarelay;

use cairn\core\network\TransactionQueue;
use cairn\core\state\BlockSection;
use cairn\platform\bedrock\SectionDecoder;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\SubChunkPacket;
use pocketmine\network\mcpe\protocol\types\SubChunkRequestResult;
use UnexpectedValueException;
use function abs;
use function floor;

final class TerrainPackets{
	public function record(TransactionQueue $queue, LevelChunkPacket|SubChunkPacket $packet, int $dimension, Vector3 $point) : void{
		$chunkX = (int) floor($point->x) >> 4;
		$chunkZ = (int) floor($point->z) >> 4;
		$baseY = match($dimension){
			0 => -4,
			1, 2 => 0,
			default => null
		};
		if($baseY === null){
			return;
		}
		$maxY = $dimension === 0 ? 19 : ($dimension === 1 ? 7 : 15);
		if($packet instanceof LevelChunkPacket){
			$position = $packet->getChunkPosition();
			$x = $position->getX();
			$z = $position->getZ();
			if($packet->getDimensionId() !== $dimension || abs($x - $chunkX) > 2 || abs($z - $chunkZ) > 2){
				return;
			}
			$changes = $queue->terrainChanges();
			//a new column invalidates old sections even when this transmission uses a blob cache
			for($y = $baseY; $y <= $maxY; ++$y){
				$changes->setSection($x, $y, $z, null);
			}
			if($packet->isCacheEnabled() || $packet->getSubChunkRequestLimit() !== null){
				return;
			}
			$count = $packet->getSubChunkCount();
			if($count > $maxY - $baseY + 1){
				return;
			}
			$reader = new ByteBufferReader($packet->getExtraPayload());
			$sections = [];
			try{
				for($i = 0; $i < $count; ++$i){
					[$y, $section] = SectionDecoder::read($reader, $baseY + $i);
					$sections[$y] = $section;
				}
			}catch(DataDecodeException|UnexpectedValueException){
				return;
			}
			foreach($sections as $y => $section){
				$changes->setSection($x, $y, $z, $section);
			}
			return;
		}

		if($packet->getDimension() !== $dimension){
			return;
		}
		$base = $packet->getBaseSubChunkPosition();
		foreach($packet->getEntries() as $entry){
			$offset = $entry->getOffset();
			$x = $base->getX() + $offset->getXOffset();
			$y = $base->getY() + $offset->getYOffset();
			$z = $base->getZ() + $offset->getZOffset();
			if(abs($x - $chunkX) > 2 || abs($z - $chunkZ) > 2 || $y < $baseY || $y > $maxY){
				continue;
			}
			$section = null;
			if(!$packet->isCacheEnabled()){
				if($entry->getRequestResult() === SubChunkRequestResult::SUCCESS_ALL_AIR){
					$section = new BlockSection([]);
				}elseif($entry->getRequestResult() === SubChunkRequestResult::SUCCESS && ($bytes = $entry->getTerrainData()) !== null){
					try{
						[, $section] = SectionDecoder::read(new ByteBufferReader($bytes), $y);
					}catch(DataDecodeException|UnexpectedValueException){
						//leave the section unknown
					}
				}
			}
			$queue->terrainChanges()->setSection($x, $y, $z, $section);
		}
	}
}
