# Audit of surviving mutations — 2026-12-03

## Scope and evidence

Source revision: [`5e319417`](https://github.com/componenta/backoff/commit/5e319417a6a277f87bd3df9dbbf22f72dacbcaaf).
[Quality run 47197533621](https://github.com/componenta/backoff/actions/runs/47197533621) passed on PHP 8.4, PHP 8.5 (including tracing JIT), and 32-bit PHP 8.4.

The mutation job on PHP 8.5.13 reports 321 detected mutations and 30 survivors out of 351 (91.45%), with no timeout or uncovered mutations. The review concerns those 30 single mutations, not arbitrary combinations of them.

A separate local differential check used PHP 8.4.24 (64-bit, CLI OPcache disabled). All 12 production PHP files and the JSON-lines oracle driver were checked against their Git blob hashes at the audited revision. Each surviving change from the CI log was applied individually to a temporary copy of the affected source, evaluated, and reverted. The unmodified source was evaluated first with the same vectors.

| Check | Count |
|---|---:|
| Exponential vectors per mutation | 44,062 |
| Of these, independent exact integer/rational reference vectors | 32,062 |
| Symmetric jitter vectors | 4,739 |
| Differential comparisons (29 exponential mutations and one jitter mutation) | 1,282,537 |
| Detected differences or PHP execution errors | 0 |

The exponential vectors included all 52 potentially fractional binary64 exponent bins, directed mantissa patterns, exact dyadic floor boundaries (using modular inverses), native integer saturation boundaries, and the large-exponent split threshold. The jitter vectors compared both the returned value and callback range, including the lower endpoint, upper endpoint, exact cap boundary and an interior draw. Random inputs used a deterministic seed of 926152.

These are differential observations on the stated local runtime, supported by the reasoning below; they are not exhaustive tests of all floats or all PHP builds. The exact references check the unmodified implementation independently. Native fractional ordinal results are compared with the unmodified implementation, not asserted to have a universally exact mathematical floor.

## Classification of the 30 survivors

All identifiers are from the cited CI mutation log and are specific to that source revision and mutation tool version.

| Location / change | Count | Mutation IDs |
|---|---:|---|
| Explicit scalar casts removed, without changing the operand value | 8 | `94d8c89cd6739333`, `a2e61553e9ccc96b`, `3300a1201ef8bca7`, `859bb291e2e29852`, `3fa5757e422db08b`, `412b00148c4e6dc3`, `8536e549a6fa66e5`, `e7a530db7f5b9b0d` |
| Integral-multiplier classification: floor replaced with round/ceil | 2 | `f7c6d54421f09b15`, `e4435011f79cf803` |
| Exact cap equality: greater-than replaced with greater-or-equal | 2 | `d51847d5a903098e`, `a1f68ffb0acfe8dc` |
| Fractional numerator split: floor replaced with round/ceil | 2 | `d8f2eb94990e1f47`, `d6ea93c7bf5e21ed` |
| Already saturated integer part: early return removed | 1 | `cbbc189b1559ef03` |
| Short fractional numerator: fast path bypassed | 2 | `5228801500df0888`, `cae9cb78b8d18490` |
| Single-limb delay: fast path narrowed or bypassed | 2 | `7b872457cc6918d2`, `a0bac313257bf324` |
| Integral exponent saturation: shortcut weakened or bypassed | 5 | `b0832ad32d6a9f29`, `4b6588e9e4ed6b62`, `3a634523d2cde991`, `ca8fdd12c0e752a8`, `8b8d2ccf121942eb` |
| Single-step integer multiplication: shortcut bypassed | 2 | `5079b0458863c6d3`, `6958a5b71854d9a2` |
| Multiplier two: guarded-shift fast path bypassed | 2 | `2394a114342f9e57`, `a32102da2ac93d55` |
| Large exponent split starts at the exact binary64 boundary | 2 | `74756012679d5c0e`, `50939f5937e1f526` |

### Arithmetic reasoning

- **Casts.** Mixed int/float arithmetic and numeric comparisons already perform the relevant conversion. In the exact fractional path, the integer part of a non-integral binary64 factor is representable without rounding. The final limb values are exact integral doubles within the native integer range, so implicit integer conversion in bitwise operations also preserves them. Explicit casts remain valuable for readability and static analysis.
- **Integral classification.** For finite positive multipliers, equality with floor, ceil or rounding to an integer identifies the same set of integral values. The native-range guard remains unchanged in these mutations.
- **Cap equality.** When the extra amount or jitter offset equals the remaining distance to the cap, adding that amount produces exactly the cap. Either branch therefore returns the same integer.
- **Limb decomposition.** Let B = 2^26, N = fraction × B², and choose high H and low L = N − H × B. Substitution of round/ceil for floor changes H and L but preserves N exactly, allowing a negative low limb. The carry calculation uses floor rather than truncation, so it remains valid with signed L. For the alternative splits, 0 ≤ H ≤ B and −B < L < B; the individual products and the magnitude of the carry sums remain below 2^53. The exact quotient and final bounded native integer are unchanged. The production floor split is retained because its nonnegative limbs give simpler invariants.
- **Exact-step shortcuts.** An already saturated integer part cannot be made smaller by a nonnegative fractional part. The general limb calculation also handles a zero low limb and a single-limb delay. Bypassing these shortcuts changes work performed, not the result.
- **Integral exponent shortcuts.** Once the exponent reaches the signed integer width minus one, any positive initial delay multiplied by an integer factor of at least two must saturate. Without the shortcut, the guarded right shift for factor two makes the comparison true, or native integer power overflows to a float and the general branch returns the cap. The single-step and factor-two shortcuts likewise agree with the general native integer-power path for their valid domain.
- **Large exponent split.** The two mutations extend the split path only to exponent 2^53 itself, which is exactly representable and divisible by 2048. Its remainder is zero; the extra power is one. No low exponent bits or accuracy are lost.

## Disposition

No actionable public-result regression was identified among these 30 survivors. Fourteen of the changes primarily bypass or narrow existing performance shortcuts. They should be assessed with performance comparisons rather than implementation-coupled tests of private branches.

Keep the production implementation and existing tests. Do not mark the survivors as excluded or reduce the mutation threshold to improve the reported score. The raw score remains 91.45%; the above analysis explains why a higher raw score is not a useful quality target by itself. Revisit this classification after relevant source, PHP arithmetic, or mutation-tool changes.

The audit does not establish an exact-floor guarantee for native fractional `delayFor()` or `nextDelay()`, which remain documented approximations. `nextDelayExact()` is the exact single-step API for the represented multiplier.
