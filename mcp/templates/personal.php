<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
/**
 * Personal page of the "MCP for Cloud" settings section: a status card (service, administrator eligibility,
 * own connection) with the Connect/Disconnect switch, the user's own OAuth connections (filled by
 * src/shared/connections.js), resource scope, automatic Mail actions and hidden items (in js/mcp-personal.js),
 * and app-password guidance. Every visible string goes through the IL10N that
 * \OC\Template\Base injects as $l, so the page follows the user language.
 *
 * @var array $_ template parameters provided by \OCA\Mcp\Settings\PersonalSettings
 * @var \OCP\IL10N $l translations for app "mcp", injected by the template engine
 */
\OCP\Util::addScript('mcp', 'mcp-personal');
\OCP\Util::addStyle('mcp', 'admin');
$escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$service = $_['global'] ? $l->t('enabled') : $l->t('disabled');
// null: the eligibility depends only on a group whose policy is indeterminate right now; it is not a refusal.
$adminEligibility = $_['eligible'] === null ? $l->t('cannot be checked right now') : ($_['eligible'] ? $l->t('allowed') : $l->t('not allowed'));
$connection = $_['connected'] ? $l->t('active') : $l->t('disconnected');
$canConnect = $_['connected'] || ($_['eligible'] === true && $_['global']);
?>
<div id="mcp-personal" class="mcp-settings">
    <div class="section mcp-block" id="mcp-personal-status">
        <h2><?= $l->t('MCP connection') ?></h2>
        <p class="mcp-endpoint"><?= $l->t('Endpoint: %s', ['<code>' . $escape($_['endpoint']) . '</code>']) ?></p>
        <div class="mcp-cards">
            <div class="mcp-card">
                <span class="mcp-card-label"><?= $l->t('Service') ?></span>
                <strong><?= $service ?></strong>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?= $l->t('Administrator eligibility') ?></span>
                <strong><?= $adminEligibility ?></strong>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?= $l->t('Your connection') ?></span>
                <strong><?= $connection ?></strong>
            </div>
        </div>
        <form method="post" action="<?= $escape($_['action']) ?>">
            <input type="hidden" name="requesttoken" value="<?= $escape($_['token']) ?>">
            <input type="hidden" name="enabled" value="<?= $_['connected'] ? '0' : '1' ?>">
            <button type="submit" class="<?= $_['connected'] ? '' : 'primary' ?>" <?= $canConnect ? '' : 'disabled' ?>><?= $_['connected'] ? $l->t('Disconnect') : $l->t('Connect') ?></button>
        </form>
        <?php if (!$canConnect) { ?>
            <p class="settings-hint mcp-hint"><?= $l->t('An administrator must turn the service on and allow your account before you can connect.') ?></p>
        <?php } ?>
        <p class="settings-hint mcp-hint"><?= $l->t('Disconnecting blocks access to this app on the next request. It does not revoke the app password; revoke that separately in Nextcloud Settings → Security.') ?></p>
    </div>

    <div class="section mcp-block" id="mcp-connections" data-scope="personal">
        <h2><?= $l->t('Your connected clients') ?></h2>
        <p class="settings-hint mcp-hint"><?= $l->t('MCP clients you signed in with OAuth. Revoking signs a client out at once; you can sign in again later.') ?></p>
        <div class="mcp-toolbar">
            <span class="mcp-pager">
                <button type="button" id="mcp-connections-prev"><?= $l->t('Previous') ?></button>
                <span id="mcp-connections-page-info"></span>
                <button type="button" id="mcp-connections-next"><?= $l->t('Next') ?></button>
            </span>
            <span class="mcp-status" id="mcp-connections-status" aria-live="polite"></span>
        </div>
        <table class="mcp-connections-table" id="mcp-connections-table" aria-busy="true">
            <thead>
                <tr>
                    <th scope="col"><?= $l->t('Client') ?></th>
                    <th scope="col"><?= $l->t('Signed in') ?></th>
                    <th scope="col"><?= $l->t('Expires') ?></th>
                    <th scope="col"><span class="hidden-visually"><?= $l->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody><tr><td colspan="4" class="mcp-empty"><?= $l->t('Loading…') ?></td></tr></tbody>
        </table>
    </div>

    <div class="section mcp-block" id="mcp-my-scope">
        <h2><?= $l->t('Resource scope') ?></h2>
        <p class="mcp-hint"><?= $l->t('Your administrator can restrict what your MCP clients reach to selected folders, calendars and task lists. It never changes what you can do in Nextcloud itself.') ?></p>
        <p id="mcp-my-scope-status" role="status" aria-live="polite"></p>
        <ul id="mcp-my-scope-list" class="mcp-scope-list"></ul>
    </div>
    <div class="section mcp-block" id="mcp-mail-automatic">
        <h2><?= $l->t('Mail actions without confirmation') ?></h2>
        <p><?= $l->t('Choose actions for each folder and its subfolders. Nothing is enabled by default; existing Mail permissions and delegation restrictions still apply. Moving a message requires permission on both source and destination. Sending always requires confirmation.') ?></p>
        <p class="settings-hint"><?= $l->t('An MCP client can perform the selected actions without asking again, including when influenced by untrusted messages. Moving to Trash can cause permanent deletion. Creating a draft can expose its content to anyone with access to Drafts. Enable only what you trust.') ?></p>
        <form id="mcp-mail-automatic-form">
            <div id="mcp-mail-automatic-list"></div>
            <p id="mcp-mail-automatic-status" role="status" aria-live="polite"></p>
            <button type="submit" id="mcp-mail-automatic-save" disabled><?= $l->t('Save Mail permissions') ?></button>
            <button type="button" id="mcp-mail-automatic-clear"><?= $l->t('Remove all Mail automatic permissions') ?></button>
        </form>
    </div>
    <div class="section mcp-block" id="mcp-files-automatic">
        <h2><?= $l->t('Files actions without confirmation') ?></h2>
        <p><?= $l->t('Choose actions for a folder and its subfolders. Nothing is enabled by default. Existing Files grants and all access protections still apply; shared, team and external folders always keep their confirmation requirement. Copying or moving requires rules for both source and destination folders. Binary uploads, sharing and other actions not listed here always require confirmation.') ?></p>
        <p class="settings-hint"><?= $l->t('An MCP client can perform selected actions without asking again, including when influenced by untrusted file content. Deletion is not recoverable through MCP. Enable only actions you trust, and do not enable deletion for folders with important data.') ?></p>
        <form id="mcp-files-automatic-form">
            <div id="mcp-files-automatic-list"></div>
            <button type="button" id="mcp-files-automatic-add"><?= $l->t('Add folder rule') ?></button>
            <p id="mcp-files-automatic-status" role="status" aria-live="polite"></p>
            <button type="submit" id="mcp-files-automatic-save" disabled><?= $l->t('Save Files permissions') ?></button>
            <button type="button" id="mcp-files-automatic-clear"><?= $l->t('Remove all automatic Files permissions') ?></button>
        </form>
    </div>
    <div class="section mcp-block" id="mcp-tool-automatic">
        <h2><?= $l->t('Other actions without confirmation') ?></h2>
        <p><?= $l->t('Choose individual MCP actions. These rules apply to all resources currently allowed by your MCP permissions and resource scope. Files and Mail keep their more specific folder rules. Nothing is enabled by default.') ?></p>
        <p class="settings-hint"><?= $l->t('An enabled action may run without asking again, including when influenced by untrusted content. Depending on the action, it may send messages, invite people, notify others, change or delete data, or have effects that cannot be undone. Existing app access, MCP grants, resource scopes and write safeguards still apply. Enable only actions whose effects you accept.') ?></p>
        <form id="mcp-tool-automatic-form">
            <div id="mcp-tool-automatic-list"></div>
            <p id="mcp-tool-automatic-status" role="status" aria-live="polite"></p>
            <button type="submit" id="mcp-tool-automatic-save" disabled><?= $l->t('Save unattended actions') ?></button>
            <button type="button" id="mcp-tool-automatic-clear"><?= $l->t('Remove all unattended actions') ?></button>
        </form>
    </div>
    <div class="section mcp-block" id="mcp-my-marks-section">
        <h2><?= $l->t('Hidden items') ?></h2>
        <div id="mcp-my-marks"></div>
    </div>
    <div class="section mcp-block" id="mcp-personal-app-password">
        <h2><?= $l->t('App password') ?></h2>
        <p class="settings-hint mcp-hint"><?= $l->t('Create an individual app password in Nextcloud Settings → Security, then use it with your Nextcloud user ID in a client that supports HTTP Basic authentication and Streamable HTTP MCP 2025-06-18. This app never asks for your Nextcloud password.') ?></p>
    </div>
</div>
