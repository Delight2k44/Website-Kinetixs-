<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reading a rotation group as a split test.
 *
 * Nothing new is measured here. Blocks sharing a group name already rotate,
 * the browser already picks one variant before an impression is booked, and
 * the statistics table already counts per block. This class only puts the
 * variants of one group next to each other and says which one is ahead.
 *
 * What it deliberately does NOT do: no significance test, no automatic winner,
 * no AI. Free reports the current standing, Pro judges whether the lead holds.
 * Everything in here is pure arithmetic on local numbers, so the feature costs
 * nothing and needs no API key of any kind.
 */
class Adjet_SplitTest {

	/**
	 * Impressions a variant needs before it takes part in the comparison.
	 *
	 * Higher than the Pro threshold on purpose (Pro starts looking at 50). Pro
	 * decides a test with a two-proportion z-test and can afford to look early;
	 * without that test the amount of data is the only brake there is. 100 is
	 * also the hard floor Pro's automation refuses to go below, however low the
	 * operator turns its setting - not what Pro asks for by default, that is
	 * five times as much.
	 */
	const MIN_IMPRESSIONS = 100;

	/**
	 * Option holding the group the operator wants evaluated.
	 */
	const GROUP_OPTION = 'adjet_splittest_group';

	/**
	 * Option holding the start date per test group (group => Y-m-d).
	 *
	 * A test starts the day its group is formed. Without that date the
	 * evaluation reads the whole selected period and mixes numbers a block
	 * collected BEFORE it became a variant into the comparison - on a live
	 * site that crowned a one-day-old block the absurd winner against 6,000
	 * impressions from another era.
	 */
	const STARTED_OPTION = 'adjet_splittest_started';

	/**
	 * Rotation groups with at least two blocks, in other words: split tests.
	 *
	 * Disabled blocks stay in their group. Whoever pauses a variant should keep
	 * seeing its numbers, otherwise half the test disappears from the record.
	 *
	 * A group only counts as a test when all of its blocks share one placement.
	 * The rotation runs per group AND placement (see Adjet_Inserter: the dedupe
	 * key is group|placement, and group_siblings() filters on the placement as
	 * well). Two blocks of one group in different automatic placements are
	 * therefore both rendered on the same page instead of against each other -
	 * putting them side by side as variants would measure the position, not the
	 * variant, and call something a test that never took place. A group with a
	 * single placement covers both real cases: the automatic slots and the
	 * shortcode [adjet_ad_group], where every block carries the placement
	 * "manual".
	 *
	 * @return array group => array of blocks.
	 */
	public static function groups() {
		return self::group_blocks( Adjet_Data::get_blocks() );
	}

	/**
	 * Same rule on a given block list, pure and reusable: the write path in
	 * Adjet_Data has the new list in hand before it is stored and must not
	 * re-read options.
	 *
	 * @param array $blocks Block list.
	 * @return array group => array of blocks.
	 */
	public static function group_blocks( $blocks ) {
		$groups = array();
		foreach ( $blocks as $block ) {
			$group = isset( $block['group'] ) ? sanitize_key( $block['group'] ) : '';
			if ( '' === $group ) {
				continue;
			}
			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = array();
			}
			$groups[ $group ][] = $block;
		}

		return array_filter(
			$groups,
			static function ( $blocks ) {
				return count( $blocks ) >= 2 && count( array_unique( array_column( $blocks, 'placement' ) ) ) === 1;
			}
		);
	}

	/**
	 * Keep the start dates in step with a block list: every current test has
	 * exactly one date, new tests get today, vanished tests lose theirs (so a
	 * re-formed group starts a fresh test with a fresh clock). Pure function.
	 *
	 * @param array  $blocks Block list.
	 * @param array  $stored Stored map group => Y-m-d.
	 * @param string $today  Site-local date Y-m-d.
	 * @return array Updated map.
	 */
	public static function sync_start_map( $blocks, $stored, $today ) {
		$out = array();
		foreach ( array_keys( self::group_blocks( $blocks ) ) as $group ) {
			$out[ $group ] = isset( $stored[ $group ] ) ? $stored[ $group ] : $today;
		}
		return $out;
	}

	/**
	 * Sync the stored start dates against the stored blocks and return them.
	 *
	 * Called from the one write path in Adjet_Data (every block write runs
	 * through there) and from the split test page, so groups formed before
	 * this option existed get a date the first time anyone looks at them.
	 *
	 * @param array|null $blocks Block list, null = read the stored blocks.
	 * @return array group => Y-m-d.
	 */
	public static function sync_started( $blocks = null ) {
		if ( null === $blocks ) {
			$blocks = Adjet_Data::get_blocks();
		}
		$stored = get_option( self::STARTED_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$map    = self::sync_start_map( $blocks, $stored, current_time( 'Y-m-d' ) );
		if ( $map !== $stored ) {
			update_option( self::STARTED_OPTION, $map, false );
		}
		return $map;
	}

	/**
	 * Start date of a test group, or '' when none is recorded.
	 *
	 * @param string $group Group name.
	 * @return string Y-m-d or ''.
	 */
	public static function started_at( $group ) {
		$stored = get_option( self::STARTED_OPTION, array() );
		return ( is_array( $stored ) && isset( $stored[ $group ] ) ) ? (string) $stored[ $group ] : '';
	}

	/**
	 * The one group Free evaluates.
	 *
	 * Free does not limit how many tests may RUN, that would mean crippling the
	 * rotation itself. It limits how many can be read at once, and the operator
	 * picks which one with a single click.
	 *
	 * The fallback when nothing is picked (or the pick is gone) is the group
	 * holding the lowest block id, so: the test that was created first. Block
	 * ids are never reused, which makes that anchor permanent. Sorting by group
	 * name would move the evaluation on a rename, and picking the busiest group
	 * would quietly show a different test from one day to the next.
	 *
	 * Hard-coded here rather than routed through Adjet_Features::limit(): Free
	 * and Pro are separate plugins that refuse to run side by side, so no
	 * filter of Pro's can ever reach this line.
	 *
	 * @param array $groups Result of groups().
	 * @return string Group name, empty when there is no group at all.
	 */
	public static function selected_group( $groups ) {
		if ( empty( $groups ) ) {
			return '';
		}

		$picked = sanitize_key( (string) get_option( self::GROUP_OPTION, '' ) );
		if ( '' !== $picked && isset( $groups[ $picked ] ) ) {
			return $picked;
		}

		$first  = '';
		$lowest = 0;
		foreach ( $groups as $group => $blocks ) {
			$min = min( array_map( 'intval', array_column( $blocks, 'id' ) ) );
			if ( '' === $first || $min < $lowest ) {
				$lowest = $min;
				$first  = $group;
			}
		}

		return $first;
	}

	/**
	 * Evaluate one group: impressions, clicks and CTR per variant.
	 *
	 * @param array  $blocks Blocks of the group.
	 * @param int    $days   Period in days (0 = all time).
	 * @param string $group  Group name; with a recorded start date the count
	 *                       begins there, never before it.
	 * @return array variants[], leader (block id or 0), consent (bool).
	 */
	public static function analyze( $blocks, $days = 30, $group = '' ) {
		$totals   = self::window_totals( $days, '' !== $group ? self::started_at( $group ) : '' );
		$variants = array();
		$consent  = false;

		foreach ( $blocks as $block ) {
			$bid  = (int) $block['id'];
			$impr = isset( $totals[ $bid ]['impression'] ) ? (int) $totals[ $bid ]['impression'] : 0;
			$clk  = isset( $totals[ $bid ]['click'] ) ? (int) $totals[ $bid ]['click'] : 0;

			if ( isset( $block['template'] ) && 'consent' === $block['template'] ) {
				$consent = true;
			}

			$variants[] = array(
				'id'          => $bid,
				'name'        => ( isset( $block['name'] ) && '' !== $block['name'] ) ? $block['name'] : ( '#' . $bid ),
				'enabled'     => ! empty( $block['enabled'] ),
				'weight'      => isset( $block['weight'] ) ? (int) $block['weight'] : 0,
				'impressions' => $impr,
				'clicks'      => $clk,
				'ctr'         => Adjet_Stats::ctr( $clk, $impr ),
			);
		}

		return array(
			'variants' => $variants,
			// A consent banner is answered, not clicked: its buttons set a
			// cookie and never fire a click event, so its CTR is near zero no
			// matter how well it works. Comparing that against an ad would
			// name a perfectly good banner as the loser.
			'leader'   => $consent ? 0 : self::leader( $variants ),
			'gap'      => $consent ? 0.0 : self::gap( $variants ),
			'consent'  => $consent,
		);
	}

	/**
	 * Totals limited to the selected period AND the test's start date.
	 *
	 * The later of the two boundaries wins: "30 days" on a test formed
	 * yesterday counts from yesterday, "7 days" on a month-old test counts
	 * the 7 days. Without a recorded start (no test picked, or a caller
	 * without a group) the plain period keeps working as before.
	 *
	 * @param int    $days  Period in days (0 = all time).
	 * @param string $since Start date Y-m-d or ''.
	 * @return array block_id => array( 'impression' => int, 'click' => int )
	 */
	private static function window_totals( $days, $since ) {
		if ( '' === $since ) {
			return Adjet_Stats::totals( $days );
		}
		$now  = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$from = $days > 0 ? max( Adjet_Stats::window_start( $days, $now ), $since ) : $since;

		return Adjet_Stats::totals_between( $from, gmdate( 'Y-m-d', $now ) );
	}

	/**
	 * The variants that may take part in the comparison, best rate first.
	 *
	 * Two filters, both necessary. Enough impressions, so a variant at 100
	 * cannot be beaten by one at three. And switched on: a paused variant keeps
	 * its numbers in the table, but it is not running against anything, so it
	 * cannot be "ahead right now" while its own row says "Paused".
	 *
	 * @param array $variants Variants from analyze().
	 * @return array
	 */
	private static function ranked( $variants ) {
		$ranked = array();
		foreach ( $variants as $variant ) {
			if ( ! empty( $variant['enabled'] ) && $variant['impressions'] >= self::MIN_IMPRESSIONS ) {
				$ranked[] = $variant;
			}
		}

		usort(
			$ranked,
			static function ( $a, $b ) {
				return $b['ctr'] <=> $a['ctr'];
			}
		);

		return $ranked;
	}

	/**
	 * How far along the data collection is, from 0.0 to 1.0.
	 *
	 * The needle of the free gauge. A test is only as far as its weakest
	 * RUNNING variant, so that one is measured against the threshold. Fewer
	 * than two running variants means there is no race at all: 0.0. This is
	 * deliberately about the AMOUNT of data, never about significance; the
	 * free line does not calculate whether a lead will hold.
	 *
	 * @param array $variants  Variants from analyze().
	 * @param int   $threshold Impressions each variant needs.
	 * @return float 0.0 to 1.0.
	 */
	public static function data_progress( $variants, $threshold = self::MIN_IMPRESSIONS ) {
		$threshold = max( 1, (int) $threshold );
		$running   = array();
		foreach ( (array) $variants as $variant ) {
			if ( ! empty( $variant['enabled'] ) ) {
				$running[] = isset( $variant['impressions'] ) ? (int) $variant['impressions'] : 0;
			}
		}
		if ( count( $running ) < 2 ) {
			return 0.0;
		}

		return (float) min( 1.0, min( $running ) / $threshold );
	}

	/**
	 * Which variant is ahead right now, or 0 when nothing is.
	 *
	 * Two running variants over the threshold, and a rate that actually
	 * differs, because a tie has no leader. Nothing else: how big the lead is
	 * and whether it will hold is a different question, and Free deliberately
	 * does not answer it. The interface prints the gap next to the badge so
	 * that a single click of difference is visible as a single click.
	 *
	 * @param array $variants Variants from analyze().
	 * @return int Block id of the leader, or 0.
	 */
	public static function leader( $variants ) {
		$ranked = self::ranked( $variants );
		if ( count( $ranked ) < 2 ) {
			return 0;
		}

		return $ranked[0]['ctr'] > $ranked[1]['ctr'] ? (int) $ranked[0]['id'] : 0;
	}

	/**
	 * How far the leader is ahead of the runner-up, in percentage points.
	 *
	 * The number the badge is missing. "Ahead right now" looks the same for a
	 * lead of 0.1 points and one of 5, and only this figure tells them apart.
	 *
	 * @param array $variants Variants from analyze().
	 * @return float
	 */
	public static function gap( $variants ) {
		$ranked = self::ranked( $variants );
		if ( count( $ranked ) < 2 ) {
			return 0.0;
		}

		return (float) $ranked[0]['ctr'] - (float) $ranked[1]['ctr'];
	}
}
