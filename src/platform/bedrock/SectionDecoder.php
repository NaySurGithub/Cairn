<?php

declare(strict_types=1);

namespace cairn\platform\bedrock;

use cairn\core\state\BlockSection;
use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\VarInt;
use UnexpectedValueException;
use function in_array;
use function intdiv;

final class SectionDecoder{
	/** @return array{int, BlockSection} */
	public static function read(ByteBufferReader $reader, int $expectedY) : array{
		$format = Byte::readUnsigned($reader);
		if($format !== 8 && $format !== 9){
			throw new UnexpectedValueException("Unsupported subchunk format");
		}
		$count = Byte::readUnsigned($reader);
		$y = $format === 9 ? Byte::readSigned($reader) : $expectedY;
		if($count > 2 || $y !== $expectedY){
			throw new UnexpectedValueException("Invalid subchunk layers or Y");
		}
		$layers = [];
		for($layer = 0; $layer < $count; ++$layer){
			$header = Byte::readUnsigned($reader);
			$bits = $header >> 1;
			if(($header & 1) === 0 || !in_array($bits, [0, 1, 2, 3, 4, 5, 6, 8, 16], true)){
				throw new UnexpectedValueException("Unsupported subchunk palette");
			}
			$words = "";
			$size = 1;
			if($bits !== 0){
				$perWord = intdiv(32, $bits);
				$words = $reader->readByteArray(4 * intdiv(4096 + $perWord - 1, $perWord));
				$size = VarInt::readSignedInt($reader);
				if($size < 1 || $size > 4096 || $size > (1 << $bits)){
					throw new UnexpectedValueException("Invalid palette length");
				}
			}
			$palette = [];
			for($i = 0; $i < $size; ++$i){
				$palette[] = VarInt::readSignedInt($reader);
			}
			$layers[] = [$bits, $words, $palette];
		}
		return [$y, new BlockSection($layers)];
	}
}
