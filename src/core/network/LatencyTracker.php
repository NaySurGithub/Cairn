<?php

declare(strict_types=1);

namespace cairn\core\network;

use function abs;
use function array_key_first;
use function intdiv;
use function max;
use function min;
use function random_int;

final class LatencyTracker{
	//keep the ranges disjoint for direct echoes and both timestamp scales
	private const MIN_ID = 100_000_000;
	private const MAX_ID = 999_999_999;
	private const INTERVAL_NS = 500_000_000;
	private const TRANSACTION_INTERVAL_NS = 100_000_000;
	public const TIMEOUT_NS = 8_000_000_000;
	private const MAX_JITTER_ALLOWANCE_NS = 250_000_000;

	/** @var array<int, int> probe ID => server send time */
	private array $pending = [];
	private ?int $lastProbeNs = null;
	private int $transactionDueNs = 0;
	private TransactionQueue $transactions;
	private ?int $scale = null;
	private ?int $confirmedNs = null;
	private ?int $lastReplyNs = null;
	private ?int $rttNs = null;
	private int $jitterNs = 0;
	private int $jitterAllowanceNs = 0;
	private int $lastSampleNs = 0;

	public function __construct(private bool $stagger = false){
		$this->transactions = new TransactionQueue();
	}

	public function getTransactions() : TransactionQueue{
		return $this->transactions;
	}

	/** @param \Closure(int) : bool $send */
	public function probe(\Closure $send, int $nowNs) : void{
		$id = $this->beginProbe($nowNs);
		if($id !== null && !$send($id)){
			$this->discardProbe($id);
		}
	}

	public function beginProbe(int $nowNs, bool $scheduled = false) : ?int{
		$baseNs = $nowNs;
		if($this->lastProbeNs !== null){
			if($this->stagger){
				//allow half a tick of skew between the first input and the scheduler heartbeat
				if($nowNs - $this->lastProbeNs < 25_000_000){
					return null;
				}
			}elseif($nowNs < $this->transactionDueNs){
				//a slightly early heartbeat shouldn't move half the players into the other group
				if(!$scheduled || $nowNs + 5_000_000 < $this->transactionDueNs){
					return null;
				}
				//carry early time forward, but always measure RTT from the actual send
				$baseNs = $this->transactionDueNs;
			}
			//only consult the queue between the transaction and regular probe deadlines
			if($nowNs - $this->lastProbeNs < self::INTERVAL_NS && !$this->transactions->hasChanges()){
				return null;
			}
			$this->stagger = false;
		}
		$this->transactionDueNs = $baseNs + self::TRANSACTION_INTERVAL_NS;
		$this->lastProbeNs = $nowNs;
		$this->transactions->expire($nowNs);
		while(($id = array_key_first($this->pending)) !== null && $nowNs - $this->pending[$id] >= self::TIMEOUT_NS){
			unset($this->pending[$id]);
		}

		do{
			$id = random_int(self::MIN_ID, self::MAX_ID);
		}while(isset($this->pending[$id]));
		//freeze before calling send handlers. nested sends belong to the next probe
		$this->transactions->seal($nowNs);
		$this->pending[$id] = $nowNs;
		return $id;
	}

	public function discardProbe(int $id) : void{
		unset($this->pending[$id]);
	}

	public function hasPending() : bool{
		return $this->pending !== [];
	}

	/** @return array<int, int> */
	public function detachPending() : array{
		$pending = $this->pending;
		$this->pending = [];
		return $pending;
	}

	private static function scale(int $timestamp) : int{
		//the units differ between clients
		return match(true){
			$timestamp >= self::MIN_ID * 1_000_000 => 1_000_000,
			$timestamp >= self::MIN_ID * 1_000 => 1_000,
			default => 1
		};
	}

	public static function probeId(int $timestamp) : ?int{
		$scale = self::scale($timestamp);
		if($timestamp % $scale !== 0){
			return null;
		}
		$id = intdiv($timestamp, $scale);
		return $id >= self::MIN_ID && $id <= self::MAX_ID ? $id : null;
	}

	public function acknowledge(int $timestamp, int $nowNs) : bool{
		//the ID ranges are disjoint, so a different scale can't match a pending probe
		$scale = $this->scale ?? self::scale($timestamp);
		if($timestamp % $scale !== 0){
			return false;
		}
		$id = intdiv($timestamp, $scale);
		$sentNs = $this->pending[$id] ?? null;
		if($sentNs === null){
			return false;
		}
		unset($this->pending[$id]);
		$sampleNs = $nowNs - $sentNs;
		if($sampleNs >= self::TIMEOUT_NS){
			$this->transactions->expire($nowNs);
			return false;
		}
		if($sampleNs <= 0 || ($this->confirmedNs !== null && $sentNs <= $this->confirmedNs)){
			return false;
		}

		if($this->rttNs === null || !$this->isFresh($nowNs)){
			$this->rttNs = $sampleNs;
			$this->jitterNs = 0;
		}else{
			$errorNs = $sampleNs - $this->rttNs;
			$this->jitterNs += intdiv(abs($errorNs) - $this->jitterNs, 4);
			$this->rttNs += intdiv($errorNs, 8);
		}
		$this->jitterAllowanceNs = min(self::MAX_JITTER_ALLOWANCE_NS, 2 * $this->jitterNs);
		$this->transactions->acknowledge($sentNs, $nowNs);
		$this->scale = $scale;
		$this->confirmedNs = $sentNs;
		$this->lastSampleNs = $sampleNs;
		$this->lastReplyNs = $nowNs;
		return true;
	}

	private function isFresh(int $nowNs) : bool{
		return $this->lastReplyNs !== null && $nowNs - $this->lastReplyNs < self::TIMEOUT_NS;
	}

	public function getRttNs(int $nowNs) : ?int{
		return $this->isFresh($nowNs) ? $this->rttNs : null;
	}

	public function getJitterNs(int $nowNs) : int{
		return $this->isFresh($nowNs) ? $this->jitterNs : 0;
	}

	public function getJitterAllowanceNs(int $nowNs) : int{
		return $this->jitterAllowanceNs !== 0 && $this->isFresh($nowNs) ? $this->jitterAllowanceNs : 0;
	}

	public function getResyncIntervalNs(int $nowNs) : int{
		$rtt = $this->getRttNs($nowNs);
		if($rtt === null){
			return 2_500_000_000;
		}
		//allow for the latest spike even if the smoothed RTT is still low
		$rtt = max($rtt, $this->lastSampleNs);
		return min(self::TIMEOUT_NS, max(500_000_000, $rtt + intdiv($rtt, 2) + $this->jitterAllowanceNs));
	}

	public function getReachWindowNs(int $nowNs) : ?int{
		if($this->rttNs === null || $this->lastReplyNs === null){
			return null;
		}
		$sinceReply = $nowNs - $this->lastReplyNs;
		//even with maximum jitter this window expires before the general timeout
		if($sinceReply > self::INTERVAL_NS * 2 + $this->jitterAllowanceNs){
			return null;
		}

		//the acknowledged changes already cover the round trip. allow extra time for uneven delivery
		$spike = max(0, $this->lastSampleNs - $this->rttNs, $sinceReply - self::INTERVAL_NS);
		return min(TransactionQueue::HISTORY_NS, TransactionQueue::INTERPOLATION_NS +
			intdiv($this->rttNs, 4) + 2 * $this->jitterNs + $spike);
	}

	public function getLastConfirmedSendNs(int $nowNs) : ?int{
		return $this->isFresh($nowNs) ? $this->confirmedNs : null;
	}
}
