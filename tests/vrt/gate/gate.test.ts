import { expect, test } from '@playwright/test';
import { decide } from './decide.ts';

test('no label fails with instructions', () => {
  expect(decide({ labels: [], action: 'opened' })).toEqual({
    outcome: 'fail', rebuild: false, message: 'Add vrt:run, vrt:rebuild-and-run or vrt:skip',
  });
});

test('vrt:skip passes as skipped by label', () => {
  expect(decide({ labels: ['vrt:skip'], action: 'labeled', label: 'vrt:skip' })).toMatchObject({
    outcome: 'pass', message: 'Skipped by label',
  });
});

test('vrt:run runs', () => {
  expect(decide({ labels: ['vrt:run'], action: 'labeled', label: 'vrt:run' })).toEqual({
    outcome: 'run', rebuild: false, message: 'Running',
  });
});

test('vrt:rebuild-and-run rebuilds when added, then runs', () => {
  expect(decide({ labels: ['vrt:rebuild-and-run'], action: 'labeled', label: 'vrt:rebuild-and-run' })).toMatchObject({
    outcome: 'run', rebuild: true,
  });
});

test('vrt:rebuild-and-run on a new push runs without another rebuild', () => {
  expect(decide({ labels: ['vrt:rebuild-and-run'], action: 'synchronize' })).toMatchObject({
    outcome: 'run', rebuild: false,
  });
});

test('vrt:approved passes and names the approver', () => {
  expect(decide({ labels: ['vrt:run', 'vrt:approved'], action: 'labeled', label: 'vrt:approved', approvedBy: 'ahughes3' })).toEqual({
    outcome: 'pass', rebuild: false, message: 'Approved by ahughes3',
  });
});

test('a pass carries over to a later push', () => {
  expect(decide({ labels: ['vrt:run'], action: 'synchronize', previousPass: '0123456789abcdef' })).toMatchObject({
    outcome: 'pass', message: 'Passed on 0123456; carried over',
  });
});

test('adding vrt:run again re-runs even after a pass', () => {
  expect(decide({ labels: ['vrt:run'], action: 'labeled', label: 'vrt:run', previousPass: 'abc' })).toMatchObject({
    outcome: 'run',
  });
});

test('removing the last label fails again', () => {
  expect(decide({ labels: [], action: 'unlabeled' })).toMatchObject({ outcome: 'fail' });
});
