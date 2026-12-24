/**
 * The Tugboat API calls the suite needs: find a preview, map its URLs to
 * sites, run drush in it, and rebuild it from the base preview.
 */
import { tugboatUrlsToSites } from './env.ts';

const API = 'https://api.tugboatqa.com/v3';

/** The SU-HSDO/suhumsci repository in Tugboat. */
export const TUGBOAT_REPO = process.env.VRT_TUGBOAT_REPO || '5db08be544c5fa63ef0e09f2';

export interface Preview {
  id: string;
  name: string;
  ref: string;
  sha: string;
  state: string;
  anchor: boolean;
  mode?: string;
  default_service: string;
  urls: string[];
  provider_id?: string | number;
  build_end?: string;
}

function token(): string {
  const value = process.env.TUGBOAT_API_TOKEN;
  if (!value) {
    throw new Error(
      'TUGBOAT_API_TOKEN is not set.\n'
      + 'Fix: create a Tugboat access token (Tugboat dashboard > your user menu > Access Tokens) '
      + 'and export TUGBOAT_API_TOKEN=<TOKEN> before running.',
    );
  }
  return value;
}

/** fetch with retries when Tugboat rate-limits (429). */
async function request(url: string, init: RequestInit): Promise<Response> {
  for (let attempt = 1; ; attempt++) {
    const response = await fetch(url, init);
    if (response.status !== 429 || attempt === 6) {
      return response;
    }
    const wait = Number(response.headers.get('Retry-After')) || 5 * attempt;
    await new Promise((done) => setTimeout(done, wait * 1000));
  }
}

async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  const response = await request(`${API}${path}`, {
    ...init,
    headers: { Authorization: `Bearer ${token()}`, 'Content-Type': 'application/json', ...init.headers },
  });
  if (!response.ok && response.status !== 303) {
    throw new Error(`Tugboat API ${init.method ?? 'GET'} ${path} failed: ${response.status} ${await response.text()}`);
  }
  return response.status === 204 ? (undefined as T) : ((await response.json()) as T);
}

export async function listPreviews(repo = TUGBOAT_REPO): Promise<Preview[]> {
  return api<Preview[]>(`/repos/${repo}/previews`);
}

/** Resolves base, pr-<N> or a preview ID to a preview. */
export async function findPreview(spec: string, repo = TUGBOAT_REPO): Promise<Preview> {
  if (/^[0-9a-f]{24}$/.test(spec)) {
    return api<Preview>(`/previews/${spec}`);
  }
  const previews = await listPreviews(repo);
  const found = spec === 'base'
    ? previews.find((preview) => preview.anchor)
    : previews.find((preview) => preview.ref === spec.replace('pr-', 'pr'));
  if (!found) {
    throw new Error(`No Tugboat preview for "${spec}" in repository ${repo}. Is the preview built?`);
  }
  return found;
}

export function previewSites(preview: Preview): Map<string, string> {
  return tugboatUrlsToSites(preview.urls ?? []);
}

interface Job {
  id: string;
  result?: string;
  message?: string;
  output?: { exitCode: number | null; stdout: string; stderr: string };
}

async function waitForJob(location: string, timeoutMs: number): Promise<Job> {
  const id = location.split('/').pop();
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    // A finished job answers 303 See Other to the object it worked on, with the
    // job itself as the body. Following the redirect would return the preview,
    // which has no result, and the wait would never end.
    const job = await api<Job>(`/jobs/${id}`, { redirect: 'manual' });
    if (job.result) {
      return job;
    }
    await new Promise((done) => setTimeout(done, 3000));
  }
  throw new Error(`Tugboat job ${id} did not finish within ${Math.round(timeoutMs / 60000)} minutes`);
}

async function startJob(path: string, body: unknown): Promise<string> {
  const response = await request(`${API}${path}`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${token()}`, 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  if (response.status !== 202) {
    throw new Error(`Tugboat API POST ${path} failed: ${response.status} ${await response.text()}`);
  }
  return response.headers.get('Content-Location') ?? '';
}

/** Runs a command in the preview's default service. Wakes a suspended preview. */
export async function exec(preview: Preview, command: string[], timeoutSeconds = 120): Promise<string> {
  const location = await startJob(`/services/${preview.default_service}/exec`, { command, timeout: timeoutSeconds });
  const job = await waitForJob(location, (timeoutSeconds + 60) * 1000);
  if (job.result !== 'success' || job.output?.exitCode !== 0) {
    throw new Error(`"${command.join(' ')}" failed in Tugboat preview ${preview.id}: ${job.message ?? ''} ${job.output?.stderr ?? ''}`.trim());
  }
  return job.output.stdout;
}

/** Rebuilds a preview. A preview in Development mode copies the base preview's databases. */
export async function rebuild(preview: Preview, timeoutMinutes = 45): Promise<void> {
  const location = await startJob(`/previews/${preview.id}/rebuild`, {});
  const job = await waitForJob(location, timeoutMinutes * 60000);
  if (job.result !== 'success') {
    throw new Error(`Rebuilding Tugboat preview ${preview.id} failed: ${job.message ?? job.result}`);
  }
}
