/**
 * The pull request VRT gate: labels in, decision out.
 *
 * GitHub counts a required job skipped by `if:` as passing, so the decision
 * runs in a job that always runs, here, where each label state is testable.
 */

export const LABELS = {
  skip: 'vrt:skip',
  run: 'vrt:run',
  rebuildAndRun: 'vrt:rebuild-and-run',
  approved: 'vrt:approved',
} as const;

export interface GateInput {
  /** Labels on the pull request now. */
  labels: string[];
  /** The pull_request event action: opened, synchronize, labeled, unlabeled, reopened. */
  action: string;
  /** For a labeled event, the label just added. */
  label?: string;
  /** Who added vrt:approved, when known. */
  approvedBy?: string;
  /** The head SHA of an earlier VRT run on this pull request that passed, if any. */
  previousPass?: string;
}

export interface GateDecision {
  /** pass and fail end the gate; run captures, then passes or fails on the result. */
  outcome: 'pass' | 'fail' | 'run';
  rebuild: boolean;
  message: string;
}

export function decide(input: GateInput): GateDecision {
  const has = (label: string) => input.labels.includes(label);

  if (has(LABELS.approved)) {
    return { outcome: 'pass', rebuild: false, message: `Approved by ${input.approvedBy ?? 'a reviewer'}` };
  }
  if (has(LABELS.skip)) {
    return { outcome: 'pass', rebuild: false, message: 'Skipped by label' };
  }
  if (has(LABELS.run) || has(LABELS.rebuildAndRun)) {
    // A pass carries over to later commits: a new push doesn't re-run a
    // passed VRT. Adding a run label again re-runs it.
    if (input.action === 'synchronize' && input.previousPass) {
      return { outcome: 'pass', rebuild: false, message: `Passed on ${input.previousPass.slice(0, 7)}; carried over` };
    }
    const rebuild = has(LABELS.rebuildAndRun) && input.action === 'labeled' && input.label === LABELS.rebuildAndRun;
    return { outcome: 'run', rebuild, message: rebuild ? 'Rebuilding the preview from the base, then running' : 'Running' };
  }
  return {
    outcome: 'fail',
    rebuild: false,
    message: `Add ${LABELS.run}, ${LABELS.rebuildAndRun} or ${LABELS.skip}`,
  };
}
