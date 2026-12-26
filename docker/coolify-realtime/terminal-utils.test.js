import test from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import {
    MAX_TERMINAL_SESSION_TIMEOUT_SECONDS,
    extractSshArgs,
    extractTargetHost,
    getTerminalSessionTimeout,
    isAuthorizedTargetHost,
    isSignedTerminalCommand,
    normalizeHostForAuthorization,
} from './terminal-utils.js';

test('extractTargetHost normalizes quoted IPv4 hosts from generated ssh commands', () => {
    const sshArgs = extractSshArgs(
        "timeout 3600 ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR -o ServerAliveInterval=20 -o ConnectTimeout=10 'root'@'10.0.0.5' 'bash -se' << \\\\$abc\necho hi\nabc"
    );

    assert.equal(extractTargetHost(sshArgs), '10.0.0.5');
});

test('extractSshArgs strips shell quotes from port and user host arguments before spawning ssh', () => {
    const sshArgs = extractSshArgs(
        "timeout 3600 ssh -p '22' -o StrictHostKeyChecking=no 'root'@'10.0.0.5' 'bash -se' << \\\\$abc\necho hi\nabc"
    );

    assert.deepEqual(sshArgs.slice(0, 5), ['-p', '22', '-o', 'StrictHostKeyChecking=no', 'root@10.0.0.5']);
});

test('extractSshArgs preserves proxy command as a single normalized ssh option value', () => {
    const sshArgs = extractSshArgs(
        "timeout 3600 ssh -o ProxyCommand='cloudflared access ssh --hostname %h' -o StrictHostKeyChecking=no 'root'@'example.com' 'bash -se' << \\\\$abc\necho hi\nabc"
    );

    assert.equal(sshArgs[1], 'ProxyCommand=cloudflared access ssh --hostname %h');
    assert.equal(sshArgs[4], 'root@example.com');
});

test('isAuthorizedTargetHost matches normalized hosts against plain allowlist values', () => {
    assert.equal(isAuthorizedTargetHost("'10.0.0.5'", ['10.0.0.5']), true);
    assert.equal(isAuthorizedTargetHost('"host.docker.internal"', ['host.docker.internal']), true);
});

test('normalizeHostForAuthorization unwraps bracketed IPv6 hosts', () => {
    assert.equal(normalizeHostForAuthorization("'[2001:db8::10]'"), '2001:db8::10');
    assert.equal(isAuthorizedTargetHost("'[2001:db8::10]'", ['2001:db8::10']), true);
});

test('isAuthorizedTargetHost rejects hosts that are not in the allowlist', () => {
    assert.equal(isAuthorizedTargetHost("'10.0.0.9'", ['10.0.0.5']), false);
});


test('getTerminalSessionTimeout always enforces the maximum terminal session lifetime', () => {
    assert.equal(getTerminalSessionTimeout(null), MAX_TERMINAL_SESSION_TIMEOUT_SECONDS);
    assert.equal(getTerminalSessionTimeout(60), MAX_TERMINAL_SESSION_TIMEOUT_SECONDS);
    assert.equal(getTerminalSessionTimeout(MAX_TERMINAL_SESSION_TIMEOUT_SECONDS + 60), MAX_TERMINAL_SESSION_TIMEOUT_SECONDS);
});

const signedAt = Date.UTC(2026, 0, 1);
const signTerminalCommand = (command, terminalUserId, expires, secret = 'secret') => `${expires}.${createHmac('sha256', secret)
    .update(`terminal|${expires}|${terminalUserId}|${command}`, 'utf8')
    .digest('hex')}`;

test('isSignedTerminalCommand accepts the exact command GetCloud signed for that person', () => {
    const command = "timeout 3600 ssh 'root'@'10.0.0.5' 'bash -se' << \\$abc\necho ñ\n$abc";
    const signature = signTerminalCommand(command, 0, signedAt / 1000 + 60);

    assert.equal(isSignedTerminalCommand({ command, signature, terminalUserId: 0, secret: 'secret', now: signedAt }), true);
});

test('isSignedTerminalCommand rejects changed, borrowed, expired and unsigned commands', () => {
    const command = "ssh 'root'@'10.0.0.5' 'bash -se' << \\$abc\necho hi\n$abc";
    const signature = signTerminalCommand(command, 7, signedAt / 1000 + 60);
    const valid = { command, signature, terminalUserId: 7, secret: 'secret', now: signedAt };

    assert.equal(isSignedTerminalCommand(valid), true);
    assert.equal(isSignedTerminalCommand({ ...valid, command: `ssh -o ProxyCommand=id ${command}` }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, terminalUserId: 8 }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, terminalUserId: null }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, now: signedAt + 61_000 }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, signature: undefined }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, secret: 'other' }), false);
    assert.equal(isSignedTerminalCommand({ ...valid, secret: '' }), false);
});
