import { execFileSync } from 'node:child_process';
import path from 'node:path';

const repoRoot = path.resolve(__dirname, '../../..');
const drushBin = process.env.DRUSH ?? path.join(repoRoot, 'vendor/bin/drush');
const alias = process.env.DRUSH_ALIAS ?? '@default.local';

/**
 * Runs a Drush command against the site under test and returns trimmed stdout.
 */
export function drush(...args: string[]): string {
  return execFileSync(drushBin, [alias, ...args], { cwd: repoRoot, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

/**
 * Evaluates PHP on the site and returns its output.
 */
export function php(code: string): string {
  return drush('php:eval', code);
}

/**
 * Creates a published node and returns its ID.
 */
export function createNode(bundle: string, title: string, extra = ''): number {
  const out = php(`
    $node = \\Drupal\\node\\Entity\\Node::create(['type' => '${bundle}', 'title' => ${JSON.stringify(title)}, 'status' => 1, 'uid' => 1${extra ? ', ' + extra : ''}]);
    $node->save();
    echo $node->id();
  `);
  return Number(out.split('\n').pop());
}

/**
 * Deletes nodes created by a test.
 */
export function deleteNodes(ids: number[]): void {
  if (ids.length) {
    php(`\\Drupal::entityTypeManager()->getStorage('node')->delete(\\Drupal::entityTypeManager()->getStorage('node')->loadMultiple([${ids.join(',')}]));`);
  }
}

/**
 * Returns the ID of the first node with the given title.
 */
export function nodeIdByTitle(title: string): number {
  return Number(php(`echo current(\\Drupal::entityQuery('node')->accessCheck(FALSE)->condition('title', ${JSON.stringify(title)})->range(0, 1)->execute());`));
}
