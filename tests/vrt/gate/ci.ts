/**
 * The VRT pull request check, run by .github/workflows/vrt.yml.
 *
 * Decides from the labels (decide.ts), and for a run: waits for the Tugboat
 * preview of the head commit, rebuilds it from the base when asked, runs the
 * suite base preview -> PR preview, and updates one comment on the pull
 * request. Exits non-zero for a failed check, including any crash, so the
 * check is never left green by mistake.
 */
import { spawnSync } from 'node:child_process';
import { appendFileSync, existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { REPO_ROOT, VRT_ROOT } from '../lib/env.ts';
import { findPreview, rebuild, type Preview } from '../lib/tugboat.ts';
import { decide, LABELS } from './decide.ts';

const MARKER = '<!-- vrt-gate -->';
const PREVIEW_TIMEOUT_MINUTES = Number(process.env.VRT_PREVIEW_TIMEOUT_MINUTES) || 60;
const DOC = 'docs/VisualRegressionTesting.md';

const repo = process.env.GITHUB_REPOSITORY!;
const event = JSON.parse(readFileSync(process.env.GITHUB_EVENT_PATH!, 'utf8'));
const pr = event.pull_request;
const headSha: string = pr.head.sha;
const runUrl = `${process.env.GITHUB_SERVER_URL}/${repo}/actions/runs/${process.env.GITHUB_RUN_ID}`;

async function github<T>(path: string, init: RequestInit = {}): Promise<T> {
  const response = await fetch(`https://api.github.com/repos/${repo}${path}`, {
    ...init,
    headers: {
      Authorization: `Bearer ${process.env.GITHUB_TOKEN}`,
      Accept: 'application/vnd.github+json',
      'Content-Type': 'application/json',
    },
  });
  if (!response.ok) {
    throw new Error(`GitHub API ${init.method ?? 'GET'} ${path}: ${response.status} ${await response.text()}`);
  }
  return (await response.json()) as T;
}

async function findComment(): Promise<{ id: number; body: string } | undefined> {
  const comments = await github<{ id: number; body: string }[]>(`/issues/${pr.number}/comments?per_page=100`);
  return comments.find((comment) => comment.body.includes(MARKER));
}

async function writeComment(body: string): Promise<void> {
  const existing = await findComment();
  const full = `${MARKER}\n${body}`;
  if (existing) {
    await github(`/issues/comments/${existing.id}`, { method: 'PATCH', body: JSON.stringify({ body: full }) });
  }
  else {
    await github(`/issues/${pr.number}/comments`, { method: 'POST', body: JSON.stringify({ body: full }) });
  }
}

async function waitForPreview(): Promise<Preview> {
  const deadline = Date.now() + PREVIEW_TIMEOUT_MINUTES * 60000;
  while (Date.now() < deadline) {
    const preview = await findPreview(`pr-${pr.number}`).catch(() => undefined);
    if (preview && preview.sha === headSha && ['ready', 'suspended'].includes(preview.state)) {
      return preview;
    }
    if (preview?.sha === headSha && preview.state === 'failed') {
      throw new Error(`The Tugboat preview for ${headSha.slice(0, 7)} failed to build. Fix the build, then push or re-add the label.`);
    }
    await new Promise((done) => setTimeout(done, 30000));
  }
  throw new Error(`Tugboat preview for ${headSha.slice(0, 7)} not ready after ${PREVIEW_TIMEOUT_MINUTES} minutes`);
}

/** 12.x pull requests merged since the base preview's commit; their changes can show up as diffs. */
async function mergedSince(baseSha: string): Promise<string[]> {
  const compare = await github<{ commits: { commit: { message: string } }[] }>(`/compare/${baseSha}...${pr.base.ref}`);
  const numbers = new Set<string>();
  for (const { commit } of compare.commits) {
    const match = /^Merge pull request #(\d+)/.exec(commit.message) ?? /\(#(\d+)\)\s*$/m.exec(commit.message.split('\n')[0]);
    if (match) {
      numbers.add(`#${match[1]}`);
    }
  }
  return [...numbers];
}

interface Results {
  passed: number;
  failed: number;
  skipped: { site: string; reason: string }[];
  failures: { site?: string; scenario?: string; viewport?: string; percent?: number; sizeChanged?: boolean; error?: string; title: string }[];
}

function resultComment(results: Results, base: Preview, merged: string[]): string {
  const lines: string[] = [];
  if (results.failed === 0) {
    lines.push(`### VRT passed`, '', `${results.passed} screenshots match. <!-- vrt-pass:${headSha} -->`);
  }
  else {
    lines.push(
      `### VRT found ${results.failed} difference(s)`,
      '',
      `Open **vrt-summary.html** from the [run's artifacts](${runUrl}) to see each one.`,
      '',
      '| Site | Page | Viewport | Pixels | |',
      '|---|---|---|---|---|',
      ...results.failures.slice(0, 50).map((f) => f.error
        ? `| | ${f.title} | | | error: ${f.error} |`
        : `| ${f.site} | ${f.scenario} | ${f.viewport} | ${f.percent}% | ${f.sizeChanged ? 'height changed' : ''} |`),
      '',
      'What to do next:',
      `- Intended change: add \`${LABELS.approved}\`.`,
      `- Content drift (for example a new article on the base): add \`${LABELS.rebuildAndRun}\`. If drift remains, add \`${LABELS.approved}\`.`,
      '- Regression: fix it and push.',
      `- See [Fix a Failing Scenario](../blob/${pr.base.ref}/${DOC}#fix-a-failing-scenario).`,
    );
  }
  lines.push('', `Reference: Tugboat base preview, built from ${pr.base.ref} at ${base.sha.slice(0, 7)}.`);
  if (merged.length) {
    lines.push(`Merged into ${pr.base.ref} since then, so their changes may show as diffs here: ${merged.join(', ')}.`);
  }
  if (results.skipped.length) {
    lines.push('', `Skipped: ${results.skipped.map((s) => `${s.site} (${s.reason})`).join('; ')}.`);
  }
  return lines.join('\n');
}

async function main(): Promise<number> {
  const labels: string[] = pr.labels.map((label: { name: string }) => label.name);
  const previousPass = /<!-- vrt-pass:([0-9a-f]+) -->/.exec((await findComment())?.body ?? '')?.[1];
  const decision = decide({
    labels,
    action: event.action,
    label: event.label?.name,
    approvedBy: event.action === 'labeled' && event.label?.name === LABELS.approved ? event.sender?.login : undefined,
    previousPass,
  });
  console.log(`VRT gate: ${decision.outcome}: ${decision.message}`);
  if (process.env.GITHUB_STEP_SUMMARY) {
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, `VRT: ${decision.message}\n`);
  }
  if (decision.outcome !== 'run') {
    return decision.outcome === 'pass' ? 0 : 1;
  }

  let preview = await waitForPreview();
  if (decision.rebuild) {
    if (preview.mode && preview.mode !== 'development') {
      throw new Error(`The Tugboat preview is in ${preview.mode} mode, so a rebuild won't copy the base preview's databases. Switch it to Development mode first.`);
    }
    console.log(`VRT gate: rebuilding Tugboat preview ${preview.id} from the base`);
    await rebuild(preview);
    preview = await waitForPreview();
  }
  const base = await findPreview('base');
  const merged = await mergedSince(base.sha).catch(() => []);

  // Captures run in the pinned Playwright image (VRT_IMAGE) when set, so CI
  // renders with the same browser and fonts every time.
  const vrtArgs = ['bin/vrt.ts', '--ref=tugboat:base', `--test=tugboat:${preview.id}`];
  const image = process.env.VRT_IMAGE;
  const run = image
    ? spawnSync('docker', [
      'run', '--rm', '--ipc=host', '-v', `${REPO_ROOT}:/repo`, '-w', '/repo/tests/vrt',
      '-e', 'CI', '-e', 'TUGBOAT_API_TOKEN',
      image, 'node', ...vrtArgs,
    ], { stdio: 'inherit' })
    : spawnSync('node', vrtArgs, { cwd: VRT_ROOT, stdio: 'inherit' });
  const resultsFile = join(VRT_ROOT, 'output/results.json');
  if (!existsSync(resultsFile)) {
    throw new Error(`The VRT run crashed before writing results (exit ${run.status}). See the job log for the trace.`);
  }
  const results: Results = JSON.parse(readFileSync(resultsFile, 'utf8'));
  // A preview rebuilt during the run (the Rebuild button, or the base's weekly
  // refresh) was captured half-built, so its differences mean nothing.
  for (const [before, label] of [[preview, 'this pull request\'s'], [base, 'the base']] as const) {
    const after = await findPreview(before.id);
    if (after.sha !== before.sha || after.build_end !== before.build_end || !['ready', 'suspended'].includes(after.state)) {
      throw new Error(`The Tugboat preview for ${label} was rebuilt during the run, so its screenshots can't be trusted. Run the check again once it's ready: remove and re-add the label.`);
    }
  }
  await writeComment(resultComment(results, base, merged));
  return run.status === 0 && results.failed === 0 ? 0 : 1;
}

try {
  process.exitCode = await main();
}
catch (error) {
  console.error(`VRT gate failed: ${(error as Error).message}`);
  await writeComment(`### VRT could not run\n\n${(error as Error).message}\n\nSee the [job log](${runUrl}).`).catch(() => undefined);
  process.exitCode = 1;
}
