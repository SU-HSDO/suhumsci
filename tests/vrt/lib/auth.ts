/**
 * Logged-in scenarios: drush uli -> one-time link -> session cookie ->
 * Playwright storageState, once per site, environment and role per run.
 *
 * A uli link is a core /user/reset link, so it logs in even where
 * stanford_samlauth hides the login form. uli logs in as user 1.
 */
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { request } from '@playwright/test';
import { REPO_ROOT, VRT_ROOT, type EnvSpec } from './env.ts';
import { exec, type Preview } from './tugboat.ts';

export const AUTH_DIR = join(VRT_ROOT, '.auth');

/** The drush to run on this machine: VRT_DRUSH, else ddev drush when DDEV is set up, else vendor/bin/drush. */
export function localDrush(): string[] {
  if (process.env.VRT_DRUSH) {
    return process.env.VRT_DRUSH.split(' ');
  }
  if (existsSync(join(REPO_ROOT, '.ddev/config.yaml'))) {
    try {
      execFileSync('ddev', ['--version'], { stdio: 'ignore' });
      return ['ddev', 'drush'];
    }
    catch {
      // DDEV isn't installed; fall through to a bare-metal drush.
    }
  }
  return [join(REPO_ROOT, 'vendor/bin/drush')];
}

async function loginLink(site: string, env: EnvSpec, baseUrl: string, preview?: Preview): Promise<{ link: string; command: string }> {
  const args = [`@${site}.${env.kind === 'acquia' ? env.name : 'local'}`, 'uli', '--no-browser', `--uri=${baseUrl}`];
  if (env.kind === 'tugboat') {
    if (!preview) {
      throw new Error('A Tugboat login needs the preview');
    }
    const command = `cd "$TUGBOAT_ROOT" && vendor/bin/drush ${args.join(' ')}`;
    const output = await exec(preview, ['bash', '-c', command]);
    return { link: output.trim().split('\n').pop() ?? '', command: `Tugboat exec in preview ${preview.id}: ${command}` };
  }
  const [binary, ...prefix] = localDrush();
  const command = [binary, ...prefix, ...args].join(' ');
  const output = execFileSync(binary, [...prefix, ...args], { cwd: REPO_ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  return { link: output.trim().split('\n').pop() ?? '', command };
}

export interface HttpCredentials {
  username: string;
  password: string;
}

/**
 * Reads dev and stage's HTTP authentication (the Shield username and
 * password, stored in the hs_shield_key key) from the environment with drush,
 * so nobody copies them by hand.
 */
export function shieldCredentials(site: string, env: string): HttpCredentials {
  const [binary, ...prefix] = localDrush();
  const args = [...prefix, `@${site}.${env}`, 'key:value-get', 'hs_shield_key', '--base64'];
  try {
    const output = execFileSync(binary, args, { cwd: REPO_ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    const encoded = output.match(/[A-Za-z0-9+/]{16,}={0,2}/g)?.sort((a, b) => b.length - a.length)[0] ?? '';
    const value = JSON.parse(Buffer.from(encoded, 'base64').toString('utf8'));
    if (!value.username || !value.password) {
      throw new Error('the key has no username and password');
    }
    return { username: value.username, password: value.password };
  }
  catch (error) {
    throw new Error(
      `Couldn't read the ${env} HTTP authentication: ${(error as Error).message.split('\n')[0]}\n`
      + `Command tried: ${[binary, ...args].join(' ')}\n`
      + 'Fix: check your SSH key can reach Acquia (ddev auth ssh), or set VRT_HTTP_USER and VRT_HTTP_PASSWORD.',
    );
  }
}

/** Writes and returns the storageState path for an admin session on one site and environment. */
/** Logs in, trying twice: a one-time link occasionally comes back without a session on Acquia. */
export async function login(site: string, env: EnvSpec, baseUrl: string, httpCredentials?: HttpCredentials, preview?: Preview): Promise<string> {
  try {
    return await loginOnce(site, env, baseUrl, httpCredentials, preview);
  }
  catch {
    return loginOnce(site, env, baseUrl, httpCredentials, preview);
  }
}

async function loginOnce(site: string, env: EnvSpec, baseUrl: string, httpCredentials?: HttpCredentials, preview?: Preview): Promise<string> {
  mkdirSync(AUTH_DIR, { recursive: true });
  const file = join(AUTH_DIR, `${site}.${env.name.replace(':', '-')}.admin.json`);
  let command = 'drush uli';
  try {
    const result = await loginLink(site, env, baseUrl, preview);
    command = result.command;
    if (!/\/user\/reset\//.test(result.link)) {
      throw new Error(`drush printed no login link: "${result.link}"`);
    }
    const context = await request.newContext({ httpCredentials, ignoreHTTPSErrors: env.kind === 'local' });
    const response = await context.get(result.link, { maxRedirects: 10 });
    const state = await context.storageState({ path: file });
    await context.dispose();
    if (!response.ok() || !state.cookies.some((cookie) => /^S?SESS/.test(cookie.name))) {
      throw new Error(`following the link returned ${response.status()} without a session cookie`);
    }
    return file;
  }
  catch (error) {
    throw new Error(
      `Login failed for ${site} on ${env.name}: ${(error as Error).message.split('\n')[0]}\n`
      + `Command tried: ${command}\n`
      + 'Fix: check the site is installed and reachable there'
      + (env.kind === 'acquia' ? ', and that your SSH key can reach Acquia (ddev auth ssh, or ssh-add for bare metal).' : '.'),
    );
  }
}
