import { readFile } from 'node:fs/promises';
import { type Page, expect, test } from '@playwright/test';
import ExcelJS from 'exceljs';

async function themeContrast(page: Page): Promise<{ text: number; nonText: number }> {
  return page.locator('.app-shell').evaluate((element) => {
    const style = getComputedStyle(element);
    const rgb = (hex: string) => {
      let value = hex.trim().replace('#', '');
      if (value.length === 3) {
        value = value
          .split('')
          .map((channel) => `${channel}${channel}`)
          .join('');
      }
      return [0, 2, 4].map((index) => Number.parseInt(value.slice(index, index + 2), 16) / 255);
    };
    const luminance = (hex: string) => {
      const channels = rgb(hex).map((channel) =>
        channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4,
      );
      return 0.2126 * channels[0]! + 0.7152 * channels[1]! + 0.0722 * channels[2]!;
    };
    const ratio = (foreground: string, background: string) => {
      const values = [luminance(foreground), luminance(background)].sort((a, b) => b - a);
      return (values[0]! + 0.05) / (values[1]! + 0.05);
    };
    return {
      text: Math.min(
        ratio(style.getPropertyValue('--ink'), style.getPropertyValue('--canvas')),
        ratio(style.getPropertyValue('--muted'), style.getPropertyValue('--surface')),
        ratio(style.getPropertyValue('--brand-ink'), style.getPropertyValue('--brand-soft')),
        ratio(style.getPropertyValue('--on-brand'), style.getPropertyValue('--brand')),
      ),
      nonText: Math.min(
        ratio(style.getPropertyValue('--control-border'), style.getPropertyValue('--surface')),
        ratio(style.getPropertyValue('--focus'), style.getPropertyValue('--surface')),
      ),
    };
  });
}

async function expectHoverContrast(page: Page, scope: string) {
  const selector = `${scope} :is(button:not(:disabled), a[href], summary, [role="button"])`;
  const cdp = await page.context().newCDPSession(page);
  try {
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');
    const { root } = await cdp.send('DOM.getDocument');
    const { nodeIds } = await cdp.send('DOM.querySelectorAll', { nodeId: root.nodeId, selector });
    const failures: string[] = [];
    // The browser must clear each forced state before applying the next one.
    /* eslint-disable no-await-in-loop */
    for (const [index, nodeId] of nodeIds.entries()) {
      await cdp.send('CSS.forcePseudoState', { nodeId, forcedPseudoClasses: ['hover'] });
      failures.push(
        ...(await page
          .locator(selector)
          .nth(index)
          .evaluate((control) => {
            if (
              !control.getClientRects().length ||
              getComputedStyle(control).visibility !== 'visible'
            ) {
              return [];
            }
            const luminance = (color: string) => {
              const [red, green, blue] = color
                .slice(color.indexOf('(') + 1)
                .split(',')
                .map((part) => {
                  const channel = Number.parseFloat(part) / 255;
                  return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
                });
              return red! * 0.2126 + green! * 0.7152 + blue! * 0.0722;
            };
            const controlFailures: string[] = [];
            const elements = [control, ...control.querySelectorAll('span, strong, small, svg')];
            for (const element of elements) {
              const icon = element.tagName.toLowerCase() === 'svg';
              const text = [...element.childNodes].find(
                (node) => node.nodeType === 3 && node.textContent?.trim(),
              );
              if (
                (!icon && !text) ||
                !element.getClientRects().length ||
                element.closest('[hidden]')
              ) {
                continue;
              }
              let background = element;
              while (
                background.parentElement &&
                getComputedStyle(background).backgroundColor.startsWith('rgba(')
              ) {
                background = background.parentElement;
              }
              const foreground = luminance(getComputedStyle(element).color);
              const backdrop = luminance(getComputedStyle(background).backgroundColor);
              const ratio =
                (Math.max(foreground, backdrop) + 0.05) / (Math.min(foreground, backdrop) + 0.05);
              if (ratio < (icon ? 3 : 4.5)) {
                controlFailures.push(
                  `${text?.textContent?.trim() || control.getAttribute('aria-label') || control.className}: ${ratio.toFixed(2)}`,
                );
              }
            }
            return controlFailures;
          })),
      );
      await cdp.send('CSS.forcePseudoState', { nodeId, forcedPseudoClasses: [] });
    }
    /* eslint-enable no-await-in-loop */
    expect(failures).toEqual([]);
  } finally {
    await cdp.detach();
  }
}

async function expectCompactTransactionControls(dialog: ReturnType<Page['locator']>) {
  const oversized = await dialog
    .locator('button:visible, input:visible, select:visible')
    .evaluateAll((controls) =>
      controls
        .filter((control) => control.getBoundingClientRect().height > 56)
        .map((control) => control.getAttribute('aria-label') || control.id || control.textContent),
    );
  expect(oversized).toEqual([]);
}

async function openPaymentEditor(page: Page, row: ReturnType<Page['locator']>) {
  await row.locator('.expense-row-trigger').click();
  await page.getByRole('dialog').getByRole('button', { name: 'Zahlung bearbeiten' }).click();
}

async function expectCloseAlignment(
  container: ReturnType<Page['locator']>,
  block: 'center' | 'start',
) {
  const close = container
    .locator('button')
    .filter({ has: container.page().locator('svg path[d="M6 6l12 12M18 6L6 18"]') });
  await expect(close).toBeVisible();
  const box = (await container.boundingBox())!;
  const button = (await close.boundingBox())!;
  const icon = (await close.locator('svg').boundingBox())!;
  expect(Math.abs(button.x + button.width / 2 - (icon.x + icon.width / 2))).toBeLessThan(1);
  expect(Math.abs(button.y + button.height / 2 - (icon.y + icon.height / 2))).toBeLessThan(1);
  const inlineGap = box.x + box.width - button.x - button.width;
  expect(inlineGap).toBeGreaterThanOrEqual(0);
  expect(inlineGap).toBeLessThanOrEqual(6);
  const blockOffset =
    block === 'center' ? button.y + button.height / 2 - (box.y + box.height / 2) : button.y - box.y;
  expect(Math.abs(blockOffset)).toBeLessThan(1);
}

async function openMemberInvite(page: Page) {
  const email = page.getByLabel('WordPress-Mitglied per E-Mail hinzufügen');
  if (!(await email.isVisible())) {
    await page.getByText('Per E-Mail einladen', { exact: true }).click();
  }
  return email;
}

async function visibleTextBelow(page: Page, minimumPixels: number): Promise<string[]> {
  return page.locator('.app-shell :not(svg):not(path)').evaluateAll(
    (elements, minimum) =>
      elements
        .filter((element) => {
          const style = getComputedStyle(element);
          return (
            element.textContent?.trim() &&
            element.getClientRects().length > 0 &&
            Number.parseFloat(style.fontSize) < minimum
          );
        })
        .map((element) => `${element.tagName.toLowerCase()}: ${element.textContent?.trim()}`),
    minimumPixels,
  );
}

async function appClassesWithoutStyles(page: Page): Promise<string[]> {
  return page.locator('.app-shell').evaluate((root) => {
    const styledClasses = new Set<string>();
    const collectRules = (rules: CSSRuleList) => {
      for (const rule of Array.from(rules)) {
        if ('selectorText' in rule && typeof rule.selectorText === 'string') {
          for (const match of rule.selectorText.matchAll(/\.([a-zA-Z_][\w-]*)/g)) {
            if (match[1]) {
              styledClasses.add(match[1]);
            }
          }
        }
        if ('cssRules' in rule) {
          collectRules((rule as CSSGroupingRule).cssRules);
        }
      }
    };
    for (const sheet of Array.from(document.styleSheets)) {
      try {
        if (sheet.cssRules) {
          collectRules(sheet.cssRules);
        }
      } catch {
        // A cross-origin stylesheet cannot define the app's local component classes.
      }
    }
    const usedClasses = new Set<string>();
    for (const element of [root, ...Array.from(root.querySelectorAll<HTMLElement>('*'))]) {
      for (const name of element.classList) {
        usedClasses.add(name);
      }
    }
    return [...usedClasses].filter((name) => !styledClasses.has(name)).sort();
  });
}

test('WordPress sign-in, group creation, membership, and expense work on narrow screens', async ({
  page,
  request,
}) => {
  test.setTimeout(90_000);
  const memberEmail = process.env.WP_TEST_MEMBER_EMAIL;
  const password = process.env.WP_TEST_PASSWORD;
  const adminLogin = process.env.WP_TEST_ADMIN_LOGIN ?? 'admin';
  if (!memberEmail || !password) {
    throw new Error(
      'Set WP_TEST_MEMBER_EMAIL and WP_TEST_PASSWORD for the local WordPress E2E test.',
    );
  }

  await page.setViewportSize({ width: 390, height: 844 });
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/?splitpro_app=1');
  await expect(
    page.locator('link[rel="stylesheet"]:not([id^="splitpro-app-"]), style[id]'),
  ).toHaveCount(0);
  const manifestUrl = await page.locator('link[rel="manifest"]').getAttribute('href');
  expect(manifestUrl).toBeTruthy();
  const manifestResponse = await request.get(manifestUrl!);
  expect(manifestResponse.status()).toBe(200);
  const webManifest = await manifestResponse.json();
  expect(webManifest).toMatchObject({ name: 'SplitPro', display: 'standalone' });
  expect(webManifest.icons.map((icon: { sizes: string }) => icon.sizes)).toContain('192x192');
  const appIcon = webManifest.icons.find((icon: { sizes: string }) => icon.sizes === '192x192');
  expect(appIcon).toBeTruthy();
  expect((await request.get(appIcon.src)).status()).toBe(200);
  await expect(page.locator('meta[name="apple-mobile-web-app-capable"]')).toHaveAttribute(
    'content',
    'yes',
  );
  await expect(page.getByRole('heading', { name: 'Melde dich bei WordPress an' })).toBeVisible();
  const loginUrl = await page
    .getByRole('link', { name: 'Bei WordPress anmelden' })
    .getAttribute('href');
  expect(loginUrl).toBeTruthy();
  await page.goto(loginUrl!);
  await page.locator('#user_login').fill(adminLogin);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await expect(page).toHaveURL(/splitpro_app=1|\/splitpro\/?$/);
  await expect(page.getByRole('heading', { name: 'Gruppen' })).toBeVisible();
  await expect(page.locator('.workspace')).toHaveClass(/mobile-overview/);
  await expect(page.locator('.content')).toBeHidden();
  await expect(page.locator('.personal-balance-strip')).toBeVisible();
  await expect(page.locator('.personal-balance-strip')).toContainText('Gesamtbilanz');
  await expect(page.locator('.personal-balance-strip')).toContainText('Du schuldest');
  await expect(page.locator('.personal-balance-strip')).toContainText('Du bekommst');
  await expect(page.locator('.mobile-home-add')).toBeVisible();
  await expect(page.locator('.mobile-home-add')).toHaveText('Ausgabe erfassen');
  expect(await appClassesWithoutStyles(page)).toEqual([]);
  expect(await visibleTextBelow(page, 14)).toEqual([]);
  await expectHoverContrast(page, '.app-shell');
  const selectedGroupBackground = await page.locator('.app-shell').evaluate((element) => {
    const probe = document.createElement('span');
    probe.style.backgroundColor = getComputedStyle(element).getPropertyValue('--brand-soft');
    document.body.append(probe);
    const color = getComputedStyle(probe).backgroundColor;
    probe.remove();
    return color;
  });
  await page.locator('.group-option').first().click();
  await page.setViewportSize({ width: 1365, height: 900 });
  await expect(page.locator('.personal-balance-strip')).toHaveCount(0);
  expect(await appClassesWithoutStyles(page)).toEqual([]);
  await page.getByRole('link', { name: 'SplitPro Startseite' }).click();
  await expect(page.locator('.workspace')).toHaveClass(/mobile-overview/);
  await expect(page.locator('.personal-balance-strip')).toBeVisible();
  await expect(page.locator('.content')).toBeHidden();
  const desktopHomeGeometry = await page.locator('.workspace').evaluate((workspace) => ({
    balanceWidth: workspace.querySelector('.personal-balance-strip')!.getBoundingClientRect().width,
    workspaceWidth: workspace.getBoundingClientRect().width,
  }));
  expect(desktopHomeGeometry.balanceWidth).toBeGreaterThan(
    desktopHomeGeometry.workspaceWidth * 0.9,
  );
  expect(await appClassesWithoutStyles(page)).toEqual([]);
  await page.locator('.group-option').first().click();
  await expect(page.locator('.personal-balance-strip')).toHaveCount(0);
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.locator('.group-option.selected').first()).toHaveCSS(
    'background-color',
    selectedGroupBackground,
  );
  await expect(page.locator('.group-option.selected').first()).toHaveCSS('border-top-width', '2px');
  await expect(page.locator('.personal-balance-strip')).toHaveCount(0);
  expect(await appClassesWithoutStyles(page)).toEqual([]);
  await expect(page.locator('.app-shell')).toBeVisible();
  await expect(page.getByText('SplitPro wird geladen …')).toHaveCount(0);
  await expect(page.locator('.content')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Gruppen', exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Gruppen', exact: true }).click();
  await expect(page.locator('.content')).toBeHidden();
  const mobileOverviewGeometry = await page.locator('.workspace').evaluate((workspace) => {
    const balance = workspace.querySelector('.personal-balance-strip')!.getBoundingClientRect();
    const selectedGroup = workspace
      .querySelector('.group-option.selected')!
      .getBoundingClientRect();
    const addButton = workspace.querySelector('.mobile-home-add')!.getBoundingClientRect();
    return {
      balanceWidth: balance.width,
      balanceHeight: balance.height,
      currencyRows: workspace.querySelector('.overall-balance-values')?.childElementCount ?? 1,
      selectedGroupWidth: selectedGroup.width,
      selectedGroupRight: selectedGroup.right,
      balanceRight: balance.right,
      addButtonWidth: addButton.width,
      addButtonPosition: getComputedStyle(workspace.querySelector('.mobile-home-add')!).position,
    };
  });
  expect(mobileOverviewGeometry.selectedGroupWidth).toBeGreaterThan(
    mobileOverviewGeometry.balanceWidth * 0.9,
  );
  expect(mobileOverviewGeometry.balanceHeight).toBeLessThanOrEqual(
    64 + 20 * Math.max(0, mobileOverviewGeometry.currencyRows - 1),
  );
  expect(
    mobileOverviewGeometry.balanceRight - mobileOverviewGeometry.selectedGroupRight,
  ).toBeLessThanOrEqual(2);
  expect(mobileOverviewGeometry.addButtonWidth).toBeGreaterThan(
    mobileOverviewGeometry.balanceWidth * 0.9,
  );
  expect(mobileOverviewGeometry.addButtonPosition).toBe('static');
  await expect
    .poll(() => page.locator('.topbar').evaluate((element) => element.getBoundingClientRect().top))
    .toBe(0);
  await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#f4f7f9');
  await expect
    .poll(() => page.evaluate(() => document.fonts.check('14px SplitProInter')))
    .toBe(true);
  const iconAlignment = await page.evaluate(() =>
    ['.theme-toggle', '.sidebar .section-heading .icon-button'].map((selector) => {
      const button = document.querySelector(selector)?.getBoundingClientRect();
      const icon = document.querySelector(`${selector} svg`)?.getBoundingClientRect();
      return button && icon
        ? Math.max(
            Math.abs(button.left + button.width / 2 - (icon.left + icon.width / 2)),
            Math.abs(button.top + button.height / 2 - (icon.top + icon.height / 2)),
          )
        : Number.POSITIVE_INFINITY;
    }),
  );
  expect(iconAlignment[0]).toBeLessThanOrEqual(1);
  expect(iconAlignment[1]).toBeLessThanOrEqual(1);
  await page.evaluate(() => window.localStorage.removeItem('splitpro-color-theme'));
  await page.emulateMedia({ colorScheme: 'dark' });
  await expect(page.locator('.app-shell')).toHaveAttribute('data-theme', 'dark');
  await expect(page.locator('.app-shell')).toHaveCSS('color-scheme', 'dark');
  await page.emulateMedia({ colorScheme: 'light' });
  await expect(page.locator('.app-shell')).toHaveAttribute('data-theme', 'light');
  await page.getByRole('button', { name: 'Dunkelmodus aktivieren' }).click();
  await expect(page.locator('.app-shell')).toHaveAttribute('data-theme', 'dark');
  await expect(page.locator('.account-label')).toHaveCSS('color', 'rgb(176, 176, 176)');
  await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#242424');
  await expect(page.locator('.brand')).toHaveCSS('color', 'rgb(247, 247, 247)');
  await expect(page.locator('.app-shell')).toHaveCSS('--focus', '#9cd9f0');
  await expectHoverContrast(page, '.app-shell');
  const darkThemeContrast = await themeContrast(page);
  expect(darkThemeContrast.text).toBeGreaterThanOrEqual(4.5);
  expect(darkThemeContrast.nonText).toBeGreaterThanOrEqual(3);
  await page.reload();
  await expect(page.locator('.app-shell')).toHaveAttribute('data-theme', 'dark');
  await page.getByRole('button', { name: 'Hellmodus aktivieren' }).click();
  await expect(page.locator('.app-shell')).toHaveAttribute('data-theme', 'light');
  await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#f4f7f9');
  await expect(page.locator('.brand')).toHaveCSS('color', 'rgb(24, 50, 68)');
  const lightThemeContrast = await themeContrast(page);
  expect(lightThemeContrast.text).toBeGreaterThanOrEqual(4.5);
  expect(lightThemeContrast.nonText).toBeGreaterThanOrEqual(3);
  await page.setViewportSize({ width: 1365, height: 900 });
  await expect(page.locator('.mobile-home-add')).toBeHidden();
  await expect(page.locator('.personal-balance-strip')).toBeVisible();
  await expect(page.getByRole('link', { name: 'WordPress-Konto öffnen' })).toHaveAttribute(
    'href',
    /profile\.php/,
  );
  await page.getByRole('button', { name: 'Dunkelmodus aktivieren' }).click();
  await expect(page.getByRole('link', { name: 'WordPress-Konto öffnen' })).toHaveCSS(
    'color',
    'rgb(176, 176, 176)',
  );
  await page.getByRole('button', { name: 'Hellmodus aktivieren' }).click();
  await expect(page.getByRole('button', { name: 'Splitwise importieren' })).toHaveCount(0);
  await page.locator('.group-option').first().click();
  await expect(page.locator('.personal-balance-strip')).toHaveCount(0);
  const desktopLayout = await page.locator('.workspace').evaluate((workspace) => {
    const sidebar = workspace.querySelector('.sidebar')!.getBoundingClientRect();
    const content = workspace.querySelector('.content')!.getBoundingClientRect();
    return {
      display: getComputedStyle(workspace).display,
      sidebarRight: sidebar.right,
      contentLeft: content.left,
      sidebarWidth: sidebar.width,
      contentWidth: content.width,
    };
  });
  expect(desktopLayout.display).toBe('grid');
  expect(desktopLayout.contentLeft).toBeGreaterThanOrEqual(desktopLayout.sidebarRight);
  expect(desktopLayout.contentWidth).toBeGreaterThan(desktopLayout.sidebarWidth);
  expect(await visibleTextBelow(page, 14)).toEqual([]);
  await expect
    .poll(() =>
      page.locator('.sidebar').evaluate((element) => element.getBoundingClientRect().width),
    )
    .toBeGreaterThanOrEqual(270);
  await page.setViewportSize({ width: 1920, height: 1080 });
  const wideDesktopWorkspace = await page
    .locator('.workspace')
    .evaluate((element) => element.getBoundingClientRect());
  expect(wideDesktopWorkspace.width).toBe(1780);
  expect(wideDesktopWorkspace.left).toBeGreaterThan(60);
  expect(1920 - wideDesktopWorkspace.right).toBeGreaterThan(60);
  async function checkHeaderSpacing(maxHeight: number, panel: string, maxGap: number) {
    const header = (await page.locator('.topbar').boundingBox())!;
    const firstPanel = (await page.locator(panel).boundingBox())!;
    expect(header.height).toBeLessThanOrEqual(maxHeight);
    expect(firstPanel.y - header.y - header.height).toBeLessThanOrEqual(maxGap);
  }
  await checkHeaderSpacing(56, '.content', 12);
  await page.setViewportSize({ width: 960, height: 1080 });
  await checkHeaderSpacing(56, '.sidebar', 12);
  const groupsToggle = page.getByRole('button', { name: 'Gruppen', exact: true });
  const balanceToggle = page.getByRole('button', { name: 'Gruppenbilanz', exact: true });
  const activityToggle = page.getByRole('button', { name: 'Aktivität', exact: true });
  await expect(groupsToggle).toHaveAttribute('aria-expanded', 'false');
  await expect(balanceToggle).toHaveAttribute('aria-expanded', 'false');
  await expect(activityToggle).toHaveAttribute('aria-expanded', 'true');
  await expect(page.locator('#compact-group-list')).toBeHidden();
  await expect(page.locator('#compact-balances')).toBeHidden();
  await expect(page.locator('#compact-activity')).toBeVisible();
  await groupsToggle.click();
  await expect(page.locator('#compact-group-list')).toBeVisible();
  await groupsToggle.click();
  await balanceToggle.click();
  await expect(page.locator('#compact-balances')).toBeVisible();
  await balanceToggle.click();
  await activityToggle.click();
  await expect(page.locator('#compact-activity')).toBeHidden();
  await activityToggle.click();
  await expect(page.locator('#compact-activity')).toBeVisible();
  const compactSearchToggle = page.getByRole('button', { name: 'Zahlungen suchen' });
  const compactSearchBox = page.getByRole('searchbox', { name: 'Zahlungen suchen' });
  await expect(compactSearchBox).toHaveCount(0);
  await compactSearchToggle.click();
  await expect(compactSearchBox).toBeFocused();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(960);
  await compactSearchToggle.click();
  await expect(compactSearchBox).toHaveCount(0);
  await page.setViewportSize({ width: 1046, height: 980 });
  await expect(page.locator('#compact-balances')).toBeHidden();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(1046);
  await page.setViewportSize({ width: 1920, height: 1080 });
  await expect(page.locator('#compact-balances')).toBeVisible();
  await expect(balanceToggle).toBeHidden();
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Gruppen', exact: true }).click();
  await checkHeaderSpacing(52, '.personal-balance-strip', 10);
  const homeWidths = await page.locator('.workspace.mobile-overview').evaluate((workspace) => {
    const strip = workspace.querySelector('.personal-balance-strip')!;
    const list = workspace.querySelector('.group-list')!;
    return [strip.getBoundingClientRect().width, list.getBoundingClientRect().width];
  });
  expect(homeWidths[1]).toBeCloseTo(homeWidths[0]!, 0);

  const groupName = `Mobile e2e ${Date.now()}`;
  await page.getByRole('button', { name: 'Gruppe erstellen' }).first().click();
  await page.getByLabel('Gruppenname').fill(groupName);
  await page.locator('form.compact-form').getByRole('button', { name: 'Gruppe erstellen' }).click();
  await expect(page.getByRole('heading', { name: 'Gruppeneinstellungen' })).toBeVisible();
  await expect(page.locator('.page-heading')).toContainText(groupName);
  await expect(page.getByRole('searchbox', { name: 'Mitglieder nach Namen suchen' })).toBeVisible();
  await expect(page.getByLabel('WordPress-Mitglied per E-Mail hinzufügen')).toBeHidden();
  await expect(page.locator('.page-heading')).not.toContainText('EUR');
  const groupSidebarRow = page.locator('.group-option').filter({ hasText: groupName });
  await expect(groupSidebarRow).not.toContainText('EUR');
  await expect(groupSidebarRow.locator('.group-balance-summary')).toHaveText('+0,00');
  await page.setViewportSize({ width: 1280, height: 900 });
  await expect(page.getByRole('heading', { name: 'Gruppeneinstellungen' })).toBeVisible();
  await expect(page.locator('.expense-panel-heading')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Mitglieder', exact: true })).toBeVisible();
  await expect(page.locator('.group-settings-members .eyebrow')).toHaveCount(0);
  await expectHoverContrast(page, '.app-shell');
  const groupAvatar = groupSidebarRow.locator('.group-avatar');
  await expect(groupAvatar).toHaveText('ME');
  const avatarSetting = page.getByLabel('Gruppenkürzel');
  await avatarSetting.fill('ABCD');
  await page.getByRole('button', { name: 'Kürzel speichern' }).click();
  await expect(
    page.getByText('Das Gruppenkürzel darf aus bis zu drei Buchstaben bestehen.'),
  ).toBeVisible();
  await avatarSetting.fill('www');
  await page.getByRole('button', { name: 'Kürzel speichern' }).click();
  await expect(groupAvatar).toHaveText('WWW');
  await page.setViewportSize({ width: 320, height: 720 });
  await page.getByRole('button', { name: 'Gruppen', exact: true }).click();
  await expect(groupAvatar).toBeVisible();
  const avatarWidths = await groupAvatar.evaluate((element) => {
    const range = document.createRange();
    range.selectNodeContents(element);
    return { text: range.getBoundingClientRect().width, icon: element.clientWidth };
  });
  expect(avatarWidths.text).toBeLessThanOrEqual(avatarWidths.icon);
  await groupSidebarRow.click();
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await expect(avatarSetting).toHaveValue('WWW');
  await avatarSetting.clear();
  await page.getByRole('button', { name: 'Kürzel speichern' }).click();
  await expect(groupAvatar).toHaveText('ME');
  const currencyRow = page.locator('.group-currency-row');
  expect(
    await currencyRow.evaluate((element) => element.getBoundingClientRect().height),
  ).toBeLessThan(56);
  await expect(page.getByRole('button', { name: 'Archivieren' })).toBeVisible();
  await page.getByRole('button', { name: 'Ändern' }).click();
  await page.getByLabel('Gruppenwährung (ISO-Code)').fill('CHF');
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(
    page.getByText('Gruppenwährung auf CHF gesetzt. Bestehende Zahlungen bleiben unverändert.'),
  ).toBeVisible();
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await page.getByRole('button', { name: 'Ausgabe erfassen' }).click();
  await expect(page.getByLabel('Währung', { exact: true })).toHaveValue('CHF');
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await page.getByRole('button', { name: 'Ändern' }).click();
  await page.getByLabel('Gruppenwährung (ISO-Code)').fill('EUR');
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();

  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await page.setViewportSize({ width: 1920, height: 1080 });
  await expect(page.locator('.page-heading .eyebrow')).toHaveCount(0);
  await expect(page.locator('.page-heading .own-balance-inline')).toBeVisible();
  await expect(page.locator('.own-balance-inline')).toContainText('Alles ausgeglichen');
  const openGroupBalance = page.getByRole('button', { name: /Bilanz ansehen/ });
  const groupBalanceDialog = page.getByRole('dialog', { name: 'Gruppenbilanz', exact: true });
  await expect(openGroupBalance).toBeHidden();
  await expect(page.getByText('GRUPPENBILANZ', { exact: true })).toBeVisible();

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.locator('.own-balance-inline')).toBeHidden();
  await expect(page.locator('.own-balance-card')).toBeVisible();
  await expect(page.locator('#group-balances')).toBeHidden();
  const beforeBalanceScroll = await page.evaluate(() => window.scrollY);
  await openGroupBalance.click();
  await expect(groupBalanceDialog).toBeVisible();
  expect(await page.evaluate(() => window.scrollY)).toBe(beforeBalanceScroll);
  await groupBalanceDialog.getByRole('button', { name: 'Dialog schließen' }).click();
  await expect(groupBalanceDialog).toBeHidden();
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await (await openMemberInvite(page)).fill(memberEmail);
  await page.getByRole('button', { name: 'Hinzufügen', exact: true }).click();
  await expect(page.locator('.member-list')).toContainText('member');
  const adminMembers = await page.context().newPage();
  try {
    await adminMembers.goto('/wp-admin/admin.php?page=splitpro-members');
    await expect(adminMembers.getByRole('heading', { name: 'SplitPro-Mitglieder' })).toBeVisible();
    await expect(adminMembers.getByRole('columnheader', { name: 'WordPress-Konto' })).toBeVisible();
    await expect(
      adminMembers.getByRole('row').filter({ hasText: adminLogin }).getByRole('link'),
    ).toHaveAttribute('href', /profile\.php|user-edit\.php/);
  } finally {
    await adminMembers.close();
  }
  const otherMemberName = await page
    .locator('.member-chip')
    .evaluateAll((elements) =>
      elements
        .map((element) => element.querySelectorAll('span')[1]?.textContent?.trim() ?? '')
        .find((name) => name),
    );
  expect(otherMemberName).toBeTruthy();
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await page.getByRole('button', { name: 'Dunkelmodus aktivieren' }).click();
  await page.getByRole('button', { name: /Ausgabe erfassen/ }).click();
  const createExpenseDialog = page.getByRole('dialog', { name: 'Ausgabe erfassen', exact: true });
  await expect(createExpenseDialog).toBeVisible();
  await expect(
    createExpenseDialog.getByRole('button', { name: 'Ausgabe speichern' }),
  ).toBeVisible();
  const descriptionInput = createExpenseDialog.getByLabel('Beschreibung');
  await descriptionInput.click();
  await expect(descriptionInput).toBeFocused();
  await expect(descriptionInput).toHaveCSS('font-size', '16px');
  await expect(descriptionInput).toHaveCSS('height', '42px');
  await expectCompactTransactionControls(createExpenseDialog);
  const dateInputWidth = await page
    .locator('#expense-date')
    .evaluate((element) => element.getBoundingClientRect().width);
  expect(dateInputWidth).toBeLessThanOrEqual(270);
  const darkFormColors = await page
    .locator('#expense-date, #expense-currency')
    .evaluateAll((inputs) =>
      inputs.map((input) => {
        const style = getComputedStyle(input);
        return {
          color: style.color,
          background: style.backgroundColor,
          dateText: style.webkitTextFillColor,
          scheme: style.colorScheme,
        };
      }),
    );
  for (const colors of darkFormColors) {
    expect(colors.color).toBe('rgb(247, 247, 247)');
    expect(colors.background).toBe('rgb(43, 43, 43)');
    expect(colors.scheme).toBe('dark');
  }
  expect(darkFormColors[0]?.dateText).toBe('rgb(247, 247, 247)');
  await page.getByLabel('Beschreibung').fill('Mobiles Abendessen');
  await page.getByLabel('Betrag').fill('19,99');
  await expect(page.getByRole('button', { name: 'Bezahler ändern' })).toContainText('dir');
  await expect(page.getByLabel(`${adminLogin} als Zahler auswählen`)).toHaveCount(0);
  await page.getByRole('button', { name: 'Bezahler ändern' }).click();
  await expect(page.getByLabel(`${adminLogin} als Zahler auswählen`)).toBeChecked();
  await page.getByLabel(`${otherMemberName} als Zahler auswählen`).check();
  await page.getByLabel(`Von ${adminLogin} bezahlt`).fill('13,99');
  await page.getByLabel(`Von ${otherMemberName} bezahlt`).fill('6,00');
  await expect(page.getByLabel(`Von ${otherMemberName} bezahlt`)).toHaveValue('6,00');
  await page.getByLabel('Beleg anhängen').setInputFiles({
    name: 'abendessen.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from('%PDF-1.4\n%%EOF'),
  });
  await page.getByRole('button', { name: 'Ausgabe speichern' }).click();
  const dinnerRow = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'Mobiles Abendessen' });
  await expect(page.getByText('Mobiles Abendessen')).toBeVisible();
  await expect(page.getByText('19,99 €').first()).toBeVisible();
  await expect(dinnerRow.locator('.expense-date-badge')).toBeHidden();
  await expect(page.locator('.mobile-expense-day').first()).toBeVisible();
  const dayLabels = await page.locator('.mobile-expense-day').allTextContents();
  expect(new Set(dayLabels).size).toBe(dayLabels.length);
  await expect(page.locator('.expense-month-group > h3').first()).toContainText('2026');
  await page.getByRole('button', { name: 'Änderungen', exact: true }).click();
  const creationLog = page.locator('.audit-log-list > li').filter({
    has: page.getByText('Zahlung erstellt: Mobiles Abendessen', { exact: true }),
  });
  await expect(creationLog.getByText('Betrag: 19,99 €', { exact: true })).toBeVisible();
  await expect(creationLog).not.toContainText(
    /→|Beschreibung:|Währung:|Aufteilung:|Wiederholung:|Nächste Zahlung:/,
  );
  const openAuditExpense = creationLog.getByRole('button', {
    name: 'Zahlung erstellt: Mobiles Abendessen',
    exact: true,
  });
  const auditExpense = page.getByRole('dialog', { name: 'Mobiles Abendessen', exact: true });
  await openAuditExpense.click();
  await expect(auditExpense).toBeVisible();
  await auditExpense.getByRole('button', { name: 'Details schließen' }).click();
  await expect(creationLog).toBeVisible();
  await page.setViewportSize({ width: 1280, height: 900 });
  await openAuditExpense.press('Enter');
  await expect(auditExpense).toBeVisible();
  await auditExpense.getByRole('button', { name: 'Details schließen' }).click();
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Buchungen', exact: true }).click();
  const searchToggle = page.getByRole('button', { name: 'Zahlungen suchen' });
  const searchBox = page.getByRole('searchbox', { name: 'Zahlungen suchen' });
  await expect(searchBox).toHaveCount(0);
  await searchToggle.click();
  await expect(searchToggle).toHaveAttribute('aria-expanded', 'true');
  await expect(searchBox).toBeFocused();
  await searchBox.fill('Mobiles Abendessen');
  await expect(page.locator('.expense-row-trigger')).toHaveCount(1);
  await page.getByRole('searchbox', { name: 'Zahlungen suchen' }).fill('gibts nicht');
  await expect(page.getByText('Keine passenden Zahlungen.')).toBeVisible();
  const searchUserId = await page.evaluate(() => window.splitproConfig.currentUserId);
  const archivedSearch = (url: URL) =>
    (url.searchParams.get('rest_route') ?? url.pathname).endsWith('/expenses') &&
    url.searchParams.get('search') === 'Alte Zahlung aus 2018';
  await page.route(archivedSearch, async (route) => {
    await route.fulfill({
      json: [
        {
          id: '00000000-0000-4000-8000-000000000018',
          name: 'Alte Zahlung aus 2018',
          category: 'general',
          split_type: 'EQUAL',
          group_id: 0,
          paid_by: searchUserId,
          amount: '100',
          currency: 'EUR',
          original_amount: null,
          original_currency: null,
          exchange_rate: null,
          exchange_rate_date: null,
          expense_date: '2018-05-01 00:00:00',
          repeat_interval: null,
          next_repeat: null,
          recurring_id: null,
          series_active: false,
          payers: [{ user_id: String(searchUserId), amount: '100' }],
          participants: [{ user_id: String(searchUserId), amount: '100' }],
        },
      ],
    });
  });
  await page.getByRole('searchbox', { name: 'Zahlungen suchen' }).fill('Alte Zahlung aus 2018');
  await expect(page.getByText('Alte Zahlung aus 2018')).toBeVisible();
  await page.unroute(archivedSearch);
  await searchBox.press('Escape');
  await expect(searchToggle).toBeFocused();
  await expect(searchToggle).toHaveAttribute('aria-expanded', 'false');
  await expect(searchBox).toHaveCount(0);
  await expect(page.getByText('Mobiles Abendessen', { exact: true })).toBeVisible();
  const compactMobileDateMarkup = await dinnerRow
    .locator('.expense-date-badge')
    .evaluate((element) => element.textContent);
  await page.setViewportSize({ width: 1280, height: 900 });
  await expect(dinnerRow.locator('.expense-date-badge')).toBeVisible();
  await expect(dinnerRow.locator('.expense-date-desktop')).toHaveCount(0);
  expect(
    await dinnerRow.locator('.expense-date-badge').evaluate((element) => element.textContent),
  ).toBe(compactMobileDateMarkup);
  expect(compactMobileDateMarkup).toBeTruthy();
  await page.setViewportSize({ width: 390, height: 844 });
  await dinnerRow.locator('.expense-row-trigger').click();
  await expect(page.getByRole('dialog', { name: 'Mobiles Abendessen' })).toBeVisible();
  await expect(
    page.getByRole('dialog', { name: 'Mobiles Abendessen' }).locator('.eyebrow'),
  ).toHaveCount(0);
  await expect(
    page.getByRole('dialog').getByRole('button', { name: 'Zahlung bearbeiten' }),
  ).toBeVisible();
  await expect(
    page.getByRole('dialog').getByRole('button', { name: 'Zahlung löschen' }),
  ).toBeVisible();
  await page.getByRole('button', { name: 'Details schließen' }).click();
  await openPaymentEditor(page, dinnerRow);
  const receiptLink = page.getByRole('link', { name: 'abendessen.pdf' });
  await expect(receiptLink).toBeVisible();
  await expect(page.getByLabel(`${adminLogin} als Zahler auswählen`)).toBeChecked();
  await expect(page.getByLabel(`${otherMemberName} als Zahler auswählen`)).toBeChecked();
  await expect(page.getByLabel(`Von ${adminLogin} bezahlt`)).toHaveValue('13,99');
  await expect(page.getByLabel(`Von ${otherMemberName} bezahlt`)).toHaveValue('6,00');
  const receiptUrl = await receiptLink.getAttribute('href');
  const nonce = await page.evaluate(() => window.splitproConfig.nonce);
  const restUrl = await page.evaluate(() => window.splitproConfig.restUrl);
  const groupResponse = await page.request.get(`${restUrl}groups`, {
    headers: { 'X-WP-Nonce': nonce },
  });
  expect(groupResponse.status()).toBe(200);
  const testGroup = (await groupResponse.json()).find(
    (group: { name: string }) => group.name === groupName,
  );
  expect(testGroup).toBeTruthy();
  const prematureArchiveResponse = await page.request.delete(`${restUrl}groups/${testGroup.id}`, {
    headers: { 'X-WP-Nonce': nonce },
  });
  expect(prematureArchiveResponse.status()).toBe(409);
  expect((await prematureArchiveResponse.json()).code).toBe('splitpro_group_has_open_balances');
  const receiptResponse = await page.request.get(receiptUrl!, {
    headers: { 'X-WP-Nonce': nonce },
  });
  expect(receiptResponse.status()).toBe(200);
  expect(receiptResponse.headers()['content-disposition']).toContain('attachment');
  expect(await receiptResponse.body()).toEqual(Buffer.from('%PDF-1.4\n%%EOF'));
  expect((await request.get(receiptUrl!)).status()).toBe(401);
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await page.getByRole('button', { name: /Ausgabe erfassen/ }).click();
  await page.getByLabel('Beschreibung').fill('USD Restaurant');
  await page.getByLabel('Betrag').fill('12,00');
  await page.getByLabel('Währung').fill('USD');
  await page.getByRole('button', { name: 'Aufteilung ändern' }).click();
  const splitModeY = await page
    .locator('.split-mode-option')
    .evaluateAll((elements) => elements.map((element) => element.getBoundingClientRect().top));
  expect(Math.max(...splitModeY) - Math.min(...splitModeY)).toBeLessThanOrEqual(1);
  const grossAmount = page.getByLabel('Betrag', { exact: true });
  await grossAmount.fill('12,');
  await grossAmount.pressSequentially(',00');
  await expect(grossAmount).toHaveValue('12,00');
  await page
    .getByLabel(/teilen$/)
    .last()
    .uncheck();
  await page.getByRole('radio', { name: 'Anteile' }).check();
  const splitValues = page.locator('.split-member-list input');
  await expect(splitValues.first()).toHaveValue('1');
  await expect(splitValues.last()).toHaveValue('0');
  await page.getByRole('radio', { name: 'Prozent' }).check();
  await expect(splitValues.first()).toHaveValue('100,00');
  await expect(splitValues.last()).toHaveValue('0');
  await page.getByRole('radio', { name: 'Beträge' }).check();
  await expect(splitValues.first()).toHaveValue('12,00');
  await expect(splitValues.last()).toHaveValue('0');
  await page.getByRole('radio', { name: 'Gleichmäßig' }).check();
  await expect(page.getByLabel(/teilen$/).last()).not.toBeChecked();
  await page
    .getByLabel(/teilen$/)
    .last()
    .check();
  await page.getByRole('radio', { name: 'Beträge' }).check();
  await expect(splitValues.first()).toHaveValue('6,00');
  await expect(splitValues.last()).toHaveValue('6,00');
  await expect(page.getByText('Betrag vollständig verteilt')).toBeVisible();
  await expect(page.getByText(/EZB-Tageskurs vom 2026-12-22/)).toBeVisible();
  await page.getByRole('button', { name: 'Ausgabe speichern' }).click();
  await expect(page.getByText('USD Restaurant')).toBeVisible();
  const memberBalanceRow = page.locator('.group-balance-row').filter({ hasText: otherMemberName! });
  const expectBalanceAmount = async () => {
    const amount = memberBalanceRow.locator('.balance-debit');
    await expect(amount).toBeVisible();
    await expect(amount).toHaveText(/^\d/);
    await expect(amount.locator('..')).toHaveText(/^schuldet \d/);
    expect(
      await amount.evaluate(
        (element) =>
          getComputedStyle(element).color !== getComputedStyle(element.parentElement!).color,
      ),
    ).toBe(true);
  };
  await openGroupBalance.click();
  await expectBalanceAmount();
  await groupBalanceDialog.getByRole('button', { name: 'Dialog schließen' }).click();
  await page.setViewportSize({ width: 1280, height: 900 });
  await expectBalanceAmount();
  await page.getByRole('button', { name: 'Hellmodus aktivieren' }).click();
  await expectHoverContrast(page, '.app-shell');
  const themeOverride = await page.addStyleTag({
    content: 'body button:is(:hover, :active, :focus-visible) { color: white !important; }',
  });
  const memberName = memberBalanceRow.locator('.group-balance-member-name');
  await memberBalanceRow.hover();
  await expect(memberName).toHaveCSS('color', 'rgb(52, 79, 98)');
  await expect(memberBalanceRow.locator('.balance-debit')).toHaveCSS('color', 'rgb(166, 64, 64)');
  await page.mouse.down();
  try {
    await expect(memberName).toHaveCSS('color', 'rgb(52, 79, 98)');
  } finally {
    await page.mouse.move(1, 1);
    await page.mouse.up();
    await themeOverride.evaluate((element) => element.parentNode?.removeChild(element));
  }
  await page.getByRole('button', { name: 'Dunkelmodus aktivieren' }).click();
  await page.setViewportSize({ width: 390, height: 844 });
  await openGroupBalance.click();
  await memberBalanceRow.click();
  await expect(groupBalanceDialog).toBeHidden();
  const memberBalanceDialog = page.getByRole('dialog', { name: otherMemberName! });
  await expect(memberBalanceDialog).toBeVisible();
  await expect(memberBalanceDialog).toContainText(`${otherMemberName} schuldet ${adminLogin}`);
  await expect(memberBalanceDialog.getByRole('button', { name: 'Ausgleichen' })).toBeVisible();
  const memberBalanceTypeSizes = await memberBalanceDialog
    .locator('.group-balance-detail-list li')
    .evaluate((item) => ({
      description: Number.parseFloat(getComputedStyle(item).fontSize),
      amount: Number.parseFloat(
        getComputedStyle(item.querySelector('.balance-actions strong')!).fontSize,
      ),
      action: Number.parseFloat(getComputedStyle(item.querySelector('.settle-button')!).fontSize),
    }));
  expect(memberBalanceTypeSizes.description).toBeGreaterThanOrEqual(18);
  expect(memberBalanceTypeSizes.amount).toBeGreaterThanOrEqual(22);
  expect(memberBalanceTypeSizes.action).toBeGreaterThanOrEqual(15);
  expect(await visibleTextBelow(page, 14)).toEqual([]);
  await page.setViewportSize({ width: 1280, height: 900 });
  expect(await visibleTextBelow(page, 14)).toEqual([]);
  await page.setViewportSize({ width: 390, height: 844 });
  await memberBalanceDialog.getByRole('button', { name: 'Bilanzdetails schließen' }).click();
  await expect(groupBalanceDialog).toBeVisible();
  await groupBalanceDialog.getByRole('button', { name: 'Dialog schließen' }).click();
  const usdRowPersonal = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'USD Restaurant' });
  await expect(usdRowPersonal.getByText('Du · bezahlt', { exact: true })).toBeVisible();
  await expect(usdRowPersonal.getByText(`Du leihst ${otherMemberName}`)).toBeHidden();
  await expect(usdRowPersonal.locator('.mobile-expense-sign')).toHaveText('+');
  await expect(usdRowPersonal.locator('.expense-row-trigger')).toHaveAttribute(
    'aria-description',
    new RegExp(`Du leihst ${otherMemberName}`),
  );
  await expect(groupSidebarRow.locator('.group-balance-summary')).toContainText('+');
  await expect(usdRowPersonal.getByText('12,00 $', { exact: true })).toBeVisible();
  await expect(usdRowPersonal.locator('.fx-expense-note')).toContainText('umgerechnet');
  const usdRow = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'USD Restaurant' });
  await expect(usdRow).toContainText(/\d+,\d{2} €/);
  await expect(page.locator('.receipt-indicator').first()).toBeVisible();
  await page.setViewportSize({ width: 320, height: 720 });
  const narrowActivityHeader = page.locator('.expense-panel-heading');
  expect(
    await narrowActivityHeader.evaluate((header) => {
      const bounds = header.getBoundingClientRect();
      return (
        [...header.querySelectorAll('button')].every((button) => {
          const box = button.getBoundingClientRect();
          return (
            box.right <= bounds.right + 1 &&
            box.top >= bounds.top - 1 &&
            box.bottom <= bounds.bottom + 1
          );
        }) && bounds.height <= 48
      );
    }),
  ).toBe(true);
  await page.getByRole('button', { name: 'Hellmodus aktivieren' }).click();
  await expectHoverContrast(page, '.app-shell');
  const changesToggle = narrowActivityHeader.getByRole('button', { name: 'Änderungen' });
  await changesToggle.hover();
  await expect(changesToggle).toHaveCSS('color', 'rgb(32, 50, 10)');
  await page.mouse.down();
  try {
    await expect(changesToggle).toHaveCSS('color', 'rgb(32, 50, 10)');
  } finally {
    await page.mouse.move(1, 1);
    await page.mouse.up();
  }
  await page.getByRole('button', { name: 'Dunkelmodus aktivieren' }).click();
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Gruppen', exact: true }).click();
  await page.getByRole('button', { name: 'Du bekommst: Bilanzdetails öffnen' }).click();
  const personalBalanceDialog = page.getByRole('dialog', { name: 'Du bekommst' });
  await expect(personalBalanceDialog).toBeVisible();
  await expect(personalBalanceDialog).toContainText(groupName);
  await expect(personalBalanceDialog).toContainText(otherMemberName!);
  await personalBalanceDialog
    .locator('li')
    .filter({ hasText: groupName })
    .getByRole('button', { name: 'Ausgleichen' })
    .click();
  const personalSettlementDialog = page.getByRole('dialog', { name: 'Zahlung erfassen' });
  await expect(personalSettlementDialog).toBeVisible();
  await expectCompactTransactionControls(personalSettlementDialog);
  await expect(personalSettlementDialog.getByLabel('Datum', { exact: true })).toBeVisible();
  expect(
    await personalSettlementDialog.evaluate((element) => element.getBoundingClientRect().top),
  ).toBe(0);
  const dateRow = await personalSettlementDialog.locator('.expense-date-row').evaluate((row) => {
    const label = row.querySelector('label')!.getBoundingClientRect();
    const input = row.querySelector('input')!.getBoundingClientRect();
    return {
      aligned: Math.abs(label.top + label.height / 2 - input.top - input.height / 2) < 1,
      width: input.width,
    };
  });
  expect(dateRow.aligned).toBe(true);
  expect(dateRow.width).toBeLessThanOrEqual(145);

  await expect(personalSettlementDialog).toContainText(groupName);
  await expect(page.getByLabel('Wer bezahlt?').locator('option:checked')).toHaveText(
    otherMemberName!,
  );
  await expect(page.getByLabel('Wer erhält das Geld?').locator('option:checked')).toHaveText(
    'splitpro_e2e_admin_local',
  );
  await expect(personalSettlementDialog.getByLabel('Betrag', { exact: true })).not.toHaveValue('');
  await expect(personalSettlementDialog.locator('.settlement-limit-hint')).toContainText(
    /^Maximal sinnvoll: \d[\d.]*,\d{2} €/,
  );
  const settlementPayer = page.getByLabel('Wer bezahlt?');
  const originalPayerId = await settlementPayer.inputValue();
  const settlementUserId = await page.evaluate(() => window.splitproConfig.currentUserId);
  await settlementPayer.selectOption(String(settlementUserId));
  await expect(personalSettlementDialog.locator('.settlement-limit-hint')).toHaveText(
    'Maximal sinnvoll: 0,00 €',
  );
  await settlementPayer.selectOption(originalPayerId);
  await expect(personalSettlementDialog.locator('.settlement-limit-hint')).not.toHaveText(
    'Maximal sinnvoll: 0,00 €',
  );
  await page.getByRole('button', { name: 'Abbrechen' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.locator('.group-option').filter({ hasText: groupName }).click();
  await openPaymentEditor(page, usdRow);
  await page
    .getByLabel('Kommentar hinzufügen')
    .fill('Der Beleg ist vollständig (https://example.test/beleg). FTP: ftp://example.test/archiv');

  await page.getByRole('button', { name: 'Kommentar speichern' }).click();
  const receiptComment = page
    .locator('.expense-comment')
    .filter({ hasText: 'Der Beleg ist vollständig' });
  await expect(receiptComment).toBeVisible();
  const commentLink = receiptComment.getByRole('link', {
    name: 'https://example.test/beleg',
    exact: true,
  });
  await expect(commentLink).toHaveAttribute('href', 'https://example.test/beleg');
  await expect(commentLink).toHaveAttribute('target', '_blank');
  await expect(commentLink).toHaveAttribute('rel', 'noopener noreferrer');
  await expect(receiptComment.getByRole('link')).toHaveCount(1);
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await page.getByRole('button', { name: /Ausgabe erfassen/ }).click();
  await page.getByLabel('Beschreibung').fill('Gleiche Aufteilung');
  await page.getByLabel('Betrag').fill('8,00');
  await page.getByRole('button', { name: 'Aufteilung ändern' }).click();
  await page.getByRole('radio', { name: 'Gleichmäßig' }).check();
  await expect(page.getByLabel(/teilen$/)).toHaveCount(2);
  const allParticipants = page.getByRole('checkbox', { name: 'Alle', exact: true });
  await expect(allParticipants).toBeChecked();
  await allParticipants.click();
  await expect(page.locator('.split-member-list input:checked')).toHaveCount(0);
  await page
    .getByLabel(/teilen$/)
    .first()
    .check();
  await expect(allParticipants).toHaveJSProperty('indeterminate', true);
  await expect(page.getByText('Gleichmäßig (1 von 2)', { exact: true })).toBeVisible();
  await allParticipants.press('Space');
  await expect(allParticipants).toBeChecked();
  await expect(page.locator('.split-member-list input:checked')).toHaveCount(2);
  await page.getByRole('button', { name: 'Ausgabe speichern' }).click();
  await expect(page.getByText('Gleiche Aufteilung')).toBeVisible();
  const equalRow = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'Gleiche Aufteilung' });
  await openPaymentEditor(page, equalRow);
  await expectCompactTransactionControls(page.getByRole('dialog'));
  const otherContext = await page.context().browser()!.newContext({ locale: 'de-DE' });
  try {
    const otherPage = await otherContext.newPage();
    otherPage.setDefaultTimeout(10_000);
    await otherPage.goto(loginUrl!);
    await otherPage.locator('#user_login').fill(memberEmail);
    await otherPage.locator('#user_pass').fill(process.env.WP_TEST_MEMBER_PASSWORD ?? password);
    await otherPage.locator('#wp-submit').click();
    await expect(otherPage).toHaveURL(/splitpro_app=1|\/splitpro\/?$/);
    await otherPage.locator('.group-option').filter({ hasText: groupName }).click();
    await otherPage
      .locator('.expense-row-trigger')
      .filter({ hasText: 'Gleiche Aufteilung' })
      .click();
    const otherEditor = otherPage.getByRole('button', { name: 'Zahlung bearbeiten' });
    await otherEditor.click();
    await expect(otherPage.getByRole('dialog')).toContainText(
      'Diese Ausgabe wird bereits bearbeitet.',
    );
    await expect(otherPage.getByRole('dialog', { name: 'Zahlung bearbeiten' })).toHaveCount(0);

    const released = page.waitForResponse(
      (response) =>
        response.url().endsWith('/edit-lock') && response.request().method() === 'DELETE',
    );
    await page.getByRole('button', { name: 'Dialog schließen' }).click();
    expect((await released).ok()).toBe(true);
    await otherEditor.click();
    await expect(otherPage.getByRole('dialog', { name: 'Zahlung bearbeiten' })).toBeVisible();
    const releasedByOther = otherPage.waitForResponse(
      (response) =>
        response.url().endsWith('/edit-lock') && response.request().method() === 'DELETE',
    );
    await otherPage.getByRole('button', { name: 'Dialog schließen' }).click();
    expect((await releasedByOther).ok()).toBe(true);
  } finally {
    await otherContext.close();
  }
  await openPaymentEditor(page, equalRow);
  await page.getByLabel('Betrag', { exact: true }).fill('8,01');
  await page.getByRole('button', { name: 'Änderungen speichern' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(equalRow).toContainText('8,01 €');
  await page.getByRole('button', { name: 'Änderungen', exact: true }).click();
  await expect(equalRow).toHaveCount(0);
  const amountOnlyLog = page.locator('.audit-log-list > li').filter({
    has: page.getByText('Zahlung bearbeitet: Gleiche Aufteilung', { exact: true }),
  });
  await expect(amountOnlyLog.locator('small')).toHaveText(['Betrag: 8,00 € → 8,01 €']);
  await page.getByRole('button', { name: 'Buchungen', exact: true }).click();
  await expect(amountOnlyLog).toHaveCount(0);
  await expect(equalRow).toBeVisible();

  await openPaymentEditor(page, equalRow);
  await page.getByRole('button', { name: 'Bezahler ändern' }).click();
  await page.getByLabel('Beschreibung').fill('Gleiche Aufteilung bearbeitet');
  await page.getByLabel('Betrag', { exact: true }).fill('10,00');
  await page.getByLabel('Datum').fill('2026-12-21');
  await page.getByLabel(`${adminLogin} als Zahler auswählen`).uncheck();
  await page.getByLabel(`${otherMemberName} als Zahler auswählen`).check();
  await page.getByLabel(`Von ${otherMemberName} bezahlt`).fill('10,00');
  const recurrenceButton = page.locator('.expense-date-row').getByRole('button', {
    name: 'Wiederkehrende Zahlung',
  });
  await expect(recurrenceButton).toHaveAttribute('aria-pressed', 'false');
  await recurrenceButton.click();
  await expect(recurrenceButton).toHaveAttribute('aria-pressed', 'true');
  await page.getByLabel('Wiederholung', { exact: true }).selectOption('MONTHLY');
  await page.getByLabel('Nächste Zahlung').fill('2027-01-15');
  await page.getByRole('button', { name: 'Änderungen speichern' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(equalRow).toContainText('Gleiche Aufteilung bearbeitet');
  await expect(page.getByText('Monatlich', { exact: true }).first()).toBeVisible();
  await expect(page.getByText(/wiederholt monatlich/i)).toHaveCount(0);
  const updateNotice = page.locator('.content > .success-notice');
  await expect(updateNotice).toContainText('Zahlung aktualisiert.');
  await expectCloseAlignment(updateNotice, 'center');
  await page.setViewportSize({ width: 1920, height: 1080 });
  await expectCloseAlignment(updateNotice, 'center');
  const activityHeader = (await page.locator('.expense-panel-heading').boundingBox())!;
  const balanceHeader = (await page.locator('#group-balances .panel-heading').boundingBox())!;
  expect(
    Math.abs(
      activityHeader.y + activityHeader.height / 2 - (balanceHeader.y + balanceHeader.height / 2),
    ),
  ).toBeLessThan(1);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Änderungen', exact: true }).click();
  const editLog = page.locator('.audit-log-list > li').filter({
    has: page.getByText('Zahlung bearbeitet: Gleiche Aufteilung bearbeitet', { exact: true }),
  });
  await expect(editLog.getByText('Betrag: 8,01 € → 10,00 €', { exact: true })).toBeVisible();
  await expect(editLog.getByText('Wiederholung: monatlich', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Buchungen', exact: true }).click();

  await page.getByRole('button', { name: /Ausgabe erfassen/ }).click();
  await page.getByLabel('Beschreibung').fill('Wiederkehrender Beitrag');
  await page.getByLabel('Betrag').fill('9,50');
  await page.getByRole('button', { name: 'Aufteilung ändern' }).click();
  await page.getByRole('radio', { name: 'Anteile' }).check();
  await page.locator('.split-member-list input[inputmode="numeric"]').nth(0).fill('1');
  await page.locator('.split-member-list input[inputmode="numeric"]').nth(1).fill('2');
  await expect(recurrenceButton).toHaveAttribute('aria-pressed', 'false');
  await page.getByLabel('Datum').fill('2026-01-31');
  await recurrenceButton.click();
  await expect(recurrenceButton).toHaveAttribute('aria-pressed', 'true');
  const interval = page.getByLabel('Wiederholung', { exact: true });
  const nextPayment = page.getByLabel('Nächste Zahlung');
  await expect(nextPayment).toHaveValue('2026-02-28');
  await interval.selectOption('WEEKLY');
  await expect(nextPayment).toHaveValue('2026-02-07');
  await interval.selectOption('YEARLY');
  await expect(nextPayment).toHaveValue('2027-01-31');
  await interval.selectOption('MONTHLY');

  /* eslint-disable no-await-in-loop -- All sizes are checked in the same live dialog. */
  for (const width of [320, 390, 600, 1440]) {
    await page.setViewportSize({ width, height: 844 });
    if (width <= 600) {
      await expectCompactTransactionControls(page.locator('.create-expense-modal'));
    }
    const dimensions = await page.locator('.create-expense-modal').evaluate((modal) => ({
      scroll: modal.scrollWidth,
      visible: modal.clientWidth,
      overflowing: Array.from(modal.querySelectorAll('*'))
        .filter(
          (element) =>
            element.getBoundingClientRect().right > modal.getBoundingClientRect().right + 1,
        )
        .slice(0, 8)
        .map((element) => element.getAttribute('class') || element.tagName),
    }));
    expect(dimensions.scroll, JSON.stringify(dimensions)).toBeLessThanOrEqual(dimensions.visible);
    const intervalBox = await interval.boundingBox();
    const nextPaymentBox = await nextPayment.boundingBox();
    expect(intervalBox).not.toBeNull();
    expect(nextPaymentBox).not.toBeNull();
    if (width <= 390) {
      expect(nextPaymentBox!.y).toBeGreaterThan(intervalBox!.y);
    } else {
      expect(nextPaymentBox!.x).toBeGreaterThan(intervalBox!.x);
    }
  }
  await page.setViewportSize({ width: 390, height: 844 });
  /* eslint-enable no-await-in-loop */
  await page.getByLabel('Datum').fill('2026-12-22');
  await page.getByLabel('Nächste Zahlung').fill('2027-01-15');
  await page.getByRole('button', { name: 'Ausgabe speichern' }).click();
  await expect(page.getByText('Wiederkehrender Beitrag')).toBeVisible();
  await expect(page.getByText('Monatlich', { exact: true }).first()).toBeVisible();
  const recurringRow = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'Wiederkehrender Beitrag' });
  await openPaymentEditor(page, recurringRow);
  await page.getByRole('button', { name: 'Serie bearbeiten' }).click();
  await expect(page.getByRole('heading', { name: 'Serie bearbeiten' })).toBeVisible();
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await openPaymentEditor(page, recurringRow);
  await page.getByRole('button', { name: 'Serie bearbeiten' }).click();
  await expect(page.getByText(/Änderungen gelten für künftige Ausführungen/)).toBeVisible();
  await page.getByLabel('Beschreibung').fill('Wiederkehrender Beitrag aktualisiert');
  await page.getByLabel('Betrag', { exact: true }).fill('12,50');
  await page.getByRole('button', { name: 'Serie speichern' }).click();
  await expect(page.getByRole('dialog', { name: 'Serie bearbeiten' })).toBeVisible();
  await expect(
    page.getByText('Serie aktualisiert. Bisherige Zahlungen bleiben unverändert.'),
  ).toBeVisible();
  await expect(
    page.locator('.expense-month-group > ul > li').filter({ hasText: 'Wiederkehrender Beitrag' }),
  ).toContainText('9,50 €');
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  const seriesExpenseResponse = await page.request.get(
    `${restUrl}groups/${testGroup.id}/expenses`,
    {
      headers: { 'X-WP-Nonce': nonce },
    },
  );
  expect(seriesExpenseResponse.status()).toBe(200);
  const seriesExpense = (await seriesExpenseResponse.json()).find(
    (expense: { name: string }) => expense.name === 'Wiederkehrender Beitrag',
  );
  const seriesAuditResponse = await page.request.get(
    `${restUrl}groups/${testGroup.id}/expenses/${encodeURIComponent(seriesExpense.id)}/activity`,
    { headers: { 'X-WP-Nonce': nonce } },
  );
  expect(seriesAuditResponse.status(), await seriesAuditResponse.text()).toBe(200);
  await openPaymentEditor(
    page,
    page.locator('.expense-month-group > ul > li').filter({ hasText: 'Wiederkehrender Beitrag' }),
  );
  await expect(page.getByRole('heading', { name: 'Änderungsverlauf' })).toHaveCount(0);
  await page.getByRole('button', { name: 'Änderungen anzeigen' }).click();
  await expect(page.locator('.audit-log-list')).toContainText(
    'Serie bearbeitet: Wiederkehrender Beitrag aktualisiert',
  );
  await page.getByRole('button', { name: 'Änderungen ausblenden' }).click();
  await expect(page.locator('#expense-audit-panel')).toBeHidden();
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await openPaymentEditor(
    page,
    page.locator('.expense-month-group > ul > li').filter({ hasText: 'Wiederkehrender Beitrag' }),
  );
  await page.getByLabel('Beleg für Wiederkehrender Beitrag anhängen').setInputFiles({
    name: 'unzulässig.txt',
    mimeType: 'text/plain',
    buffer: Buffer.from('not a receipt'),
  });
  await expect(page.getByRole('alert')).toContainText(
    'Wähle einen Beleg im Format PDF, JPEG, PNG oder WebP.',
  );
  await page.getByRole('button', { name: 'Dialog schließen' }).click();
  await expect(page.getByRole('button', { name: 'Gruppe archivieren' })).toHaveCount(0);
  const removeHistoricalMember = page.getByRole('button', {
    name: `${otherMemberName} aus der Gruppe entfernen`,
    exact: true,
  });
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await expect(removeHistoricalMember).toHaveCount(0);
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await openGroupBalance.click();
  await expect(groupBalanceDialog.getByText(/\d+ Überweisungen?$/)).toHaveCount(0);
  await page.locator('.group-balance-row').filter({ hasText: otherMemberName! }).click();
  await page
    .getByRole('dialog', { name: otherMemberName! })
    .getByRole('button', { name: 'Ausgleichen' })
    .click();
  await expect(page.getByRole('heading', { name: 'Zahlung erfassen' })).toBeVisible();
  await expect(page.getByLabel('Wer bezahlt?').locator('option')).toHaveCount(2);
  await expect(page.getByLabel('Wer erhält das Geld?').locator('option')).toHaveCount(1);
  await expect(page.getByLabel('Betrag')).toBeVisible();
  const settlementComment = page.getByLabel('Kommentar');
  const settlementAmountBorder = await page.getByLabel('Betrag').evaluate((field) => {
    const style = getComputedStyle(field);
    return { color: style.borderTopColor, radius: style.borderTopLeftRadius };
  });
  await expect(settlementComment).toHaveCSS('border-top-style', 'solid');
  await expect(settlementComment).toHaveCSS('border-top-color', settlementAmountBorder.color);
  await expect(settlementComment).toHaveCSS(
    'border-top-left-radius',
    settlementAmountBorder.radius,
  );
  const settlementCurrency = page.getByLabel('Währung');
  await settlementCurrency.selectOption('USD');
  await expect(page.getByLabel('Betrag')).toBeVisible();
  await expect(page.getByRole('dialog', { name: 'Zahlung erfassen' })).toContainText('umgerechnet');
  await settlementComment.fill('Bar bezahlt');
  await page.getByRole('button', { name: 'Ausgleich speichern' }).click();
  await openGroupBalance.click();
  await expect(groupBalanceDialog.getByText('Alles ausgeglichen.')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(groupBalanceDialog).toBeHidden();
  const settlementRow = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'Ausgleich:' });
  await expect(settlementRow.getByText(`${otherMemberName} → dich`, { exact: true })).toBeVisible();
  await expect(settlementRow).not.toContainText(/leih/i);
  await page.setViewportSize({ width: 1365, height: 900 });
  await expect(settlementRow.getByText(`${otherMemberName} zahlt an dich`)).toBeVisible();
  await expect(settlementRow.locator('.expense-personal-item')).toHaveCount(1);
  const alignmentRows = usdRowPersonal
    .or(recurringRow)
    .or(settlementRow)
    .locator('.expense-row-trigger');
  await expect(alignmentRows).toHaveCount(3);
  async function checkExpenseAlignment(width: number) {
    await page.setViewportSize({ width, height: 900 });
    const geometry = await alignmentRows.evaluateAll((rows) =>
      rows.map((row) => {
        const rect = row.getBoundingClientRect();
        const title = row.querySelector('.expense-name-text')!.getBoundingClientRect();
        const date = row.querySelector('.expense-date-badge')!.getBoundingClientRect();
        const icon = row.querySelector('.expense-type-icon')?.getBoundingClientRect();
        const amounts = Array.from(row.querySelectorAll('.expense-personal-item strong'));
        const amountRects = amounts.map((amount) => amount.getBoundingClientRect());
        return {
          dateLeft: date.left,
          titleLeft: title.left,
          iconLeft: icon?.left ?? null,
          amountRight: amountRects[0]!.right,
          secondAmountRight: amountRects[1]?.right ?? null,
          amountBottomOffset:
            amountRects.length === 2
              ? Math.abs(amountRects[0]!.bottom - amountRects[1]!.bottom)
              : null,
          amountsRightAligned: amounts.every(
            (amount) => getComputedStyle(amount).textAlign === 'end',
          ),
          overflows: row.scrollWidth > Math.ceil(rect.width),
        };
      }),
    );
    for (const key of [
      'dateLeft',
      'titleLeft',
      'iconLeft',
      'amountRight',
      'secondAmountRight',
    ] as const) {
      const positions = geometry.flatMap((row) => row[key] ?? []);
      expect(
        Math.max(...positions) - Math.min(...positions),
        `Breite ${width}: ${key}`,
      ).toBeLessThan(1);
    }
    expect(geometry.every((row) => row.amountsRightAligned && !row.overflows)).toBe(true);
    if (width > 760) {
      expect(geometry.every((row) => (row.amountBottomOffset ?? 0) < 1)).toBe(true);
    }
  }
  await checkExpenseAlignment(1920);
  await checkExpenseAlignment(960);
  await checkExpenseAlignment(320);
  await page.setViewportSize({ width: 390, height: 844 });
  await openPaymentEditor(page, settlementRow);
  await expect(page.getByText('Bar bezahlt')).toBeVisible();
  await page.getByRole('button', { name: 'Änderungen speichern' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  const expenseBeforeRemoval = (await usdRowPersonal.textContent())!;
  const settlementBeforeRemoval = (await settlementRow.textContent())!;
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await expect(removeHistoricalMember).toBeVisible();
  page.once('dialog', (dialog) => dialog.accept());
  await removeHistoricalMember.click();
  const historicalMemberChip = page.locator('.member-chip').filter({ hasText: otherMemberName! });
  await expect(historicalMemberChip).toHaveCount(0);
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await expect(usdRowPersonal).toHaveText(expenseBeforeRemoval);
  await expect(settlementRow).toHaveText(settlementBeforeRemoval);
  await usdRowPersonal.locator('.expense-row-trigger').click();
  await expect(page.getByRole('dialog', { name: 'USD Restaurant' })).toContainText(
    otherMemberName!,
  );
  await page.getByRole('button', { name: 'Details schließen' }).click();
  await settlementRow.locator('.expense-row-trigger').click();
  await expect(page.getByRole('dialog').locator('.payment-detail-people')).toContainText(
    otherMemberName!,
  );
  await page.getByRole('button', { name: 'Details schließen' }).click();
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await (await openMemberInvite(page)).fill(memberEmail);
  await page.getByRole('button', { name: 'Hinzufügen', exact: true }).click();
  await expect(historicalMemberChip).toBeVisible();
  await expect(page.getByRole('button', { name: 'Archivieren' })).toBeVisible();
  await page.getByRole('button', { name: 'Archivieren' }).click();
  await expect(page.getByText('Archivierte Gruppe')).toBeVisible();
  await page.getByRole('button', { name: 'Wiederherstellen' }).click();
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  await expect(page.getByRole('button', { name: 'Ausgabe erfassen' })).toBeEnabled();
  const exportResponse = await page.request.get(`${restUrl}export`, {
    headers: { 'X-WP-Nonce': nonce },
  });
  expect(exportResponse.status()).toBe(200);
  const exportData = await exportResponse.json();
  expect(exportData.format).toBe('splitpro-export-v1');
  const exportedGroup = exportData.groups.find(
    (group: { name: string }) => group.name === groupName,
  );
  expect(exportedGroup.default_split).toBeNull();
  expect(
    exportData.expenses.some((expense: { name: string }) => expense.name === 'Mobiles Abendessen'),
  ).toBe(true);
  const usdExpense = exportData.expenses.find(
    (expense: { name: string }) => expense.name === 'USD Restaurant',
  );
  expect(usdExpense).toMatchObject({
    currency: 'EUR',
    original_amount: '1200',
    original_currency: 'USD',
    exchange_rate_date: '2026-12-22',
  });
  expect(BigInt(usdExpense.amount)).toBeGreaterThan(0n);
  const dinner = exportData.expenses.find(
    (expense: { name: string }) => expense.name === 'Mobiles Abendessen',
  );
  const dinnerShares = exportData.participants
    .filter((participant: { expense_id: string }) => participant.expense_id === dinner.id)
    .map((participant: { amount: string }) => participant.amount)
    .sort();
  expect(dinnerShares).toEqual(['-400', '400']);
  const dinnerPayers = exportData.payers
    .filter((payer: { expense_id: string }) => payer.expense_id === dinner.id)
    .map((payer: { amount: string }) => payer.amount)
    .sort();
  expect(dinnerPayers).toEqual(['1399', '600']);
  expect(
    exportData.comments.some(
      (comment: { body: string }) => comment.body === 'Der Beleg ist vollständig.',
    ),
  ).toBe(true);
  expect(
    exportData.attachments.some(
      (attachment: { original_name: string }) => attachment.original_name === 'abendessen.pdf',
    ),
  ).toBe(true);
  const exportDownload = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Weitere Aktionen öffnen' }).click();
  await page.getByRole('button', { name: 'Daten exportieren' }).click();
  await page.getByRole('button', { name: 'JSON (.json)', exact: true }).click();
  expect((await exportDownload).suggestedFilename()).toBe('splitpro-export.json');
  const excelPage = await page.context().newPage();
  try {
    await excelPage.setViewportSize({ width: 1280, height: 900 });
    await excelPage.goto('/?splitpro_app=1');
    const excelDownload = excelPage.waitForEvent('download');
    await excelPage.getByRole('button', { name: 'Daten exportieren', exact: true }).click();
    await excelPage.getByRole('button', { name: 'Excel (.xlsx)', exact: true }).click();
    const excel = await excelDownload;
    expect(excel.suggestedFilename()).toMatch(
      /^splitpro-export-\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}Z\.xlsx$/,
    );
    const workbook = new ExcelJS.Workbook();
    await workbook.xlsx.readFile(await excel.path());
    expect(workbook.worksheets).toHaveLength(exportData.groups.length + 1);
    expect(workbook.getWorksheet('Gesamt')?.getCell('A1').text).toBe('Gesamtbilanz');
    const groupSheet = workbook.worksheets.find((sheet) => sheet.getCell('A1').text === groupName);
    expect(
      groupSheet
        ?.getColumn('D')
        .values?.some(
          (value) =>
            value &&
            typeof value === 'object' &&
            'formula' in value &&
            value.formula?.includes('SUMIFS'),
        ),
    ).toBe(true);
    const receipt = groupSheet
      ?.getColumn('G')
      .values.find(
        (value) =>
          value &&
          typeof value === 'object' &&
          'hyperlink' in value &&
          value.text === 'Beleg öffnen',
      );
    expect(receipt).toBeTruthy();
    if (receipt && typeof receipt === 'object' && 'hyperlink' in receipt) {
      expect((await excelPage.request.get(receipt.hyperlink)).status()).toBe(200);
      expect((await request.get(receipt.hyperlink)).ok()).toBe(false);
    }
  } finally {
    await excelPage.close();
  }

  const invitedEmail = `splitpro-invite-${Date.now()}@example.test`;
  await page.getByRole('button', { name: 'Einstellungen' }).click();
  await (await openMemberInvite(page)).fill(invitedEmail);
  const removableTestDisplayName = 'Alex E2E Gast';
  await page.getByLabel('Anzeigename für neue Personen').fill(removableTestDisplayName);
  await page.getByRole('button', { name: 'Hinzufügen', exact: true }).click();
  await expect(page.getByText(/Subscriber-Konto erstellt/)).toBeVisible();
  const removableTestMember = page
    .locator('.member-chip')
    .filter({ hasText: removableTestDisplayName });
  await expect(removableTestMember).toBeVisible();
  const secondInvitedEmail = `splitpro-invite-retained-${Date.now()}@example.test`;
  await (await openMemberInvite(page)).fill(secondInvitedEmail);
  await page.getByRole('button', { name: 'Hinzufügen', exact: true }).click();
  await expect(page.getByText(/Subscriber-Konto erstellt/)).toBeVisible();
  page.once('dialog', (dialog) => dialog.accept());
  await removableTestMember
    .getByRole('button', { name: `${removableTestDisplayName} aus der Gruppe entfernen` })
    .click();
  await expect(removableTestMember).toHaveCount(0);
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  const groupMembersResponse = await page.request.get(`${restUrl}groups/${testGroup.id}/members`, {
    headers: { 'X-WP-Nonce': nonce },
  });
  expect(groupMembersResponse.status()).toBe(200);
  const groupMembers = await groupMembersResponse.json();
  const currentUserId = await page.evaluate(() => window.splitproConfig.currentUserId);
  const otherMemberIds = groupMembers
    .map((member: { id: number }) => member.id)
    .filter((id: number) => id !== currentUserId);
  expect(otherMemberIds.length).toBeGreaterThanOrEqual(2);
  const unrelatedExpenseResponse = await page.request.post(
    `${restUrl}groups/${testGroup.id}/expenses`,
    {
      headers: { 'X-WP-Nonce': nonce },
      data: {
        name: 'Zahlung ohne mich',
        currency: 'EUR',
        split_type: 'SETTLEMENT',
        paid_by: otherMemberIds[0],
        amount: '500',
        participants: [
          { user_id: otherMemberIds[0], amount: '500' },
          { user_id: otherMemberIds[1], amount: '-500' },
        ],
      },
    },
  );
  expect(unrelatedExpenseResponse.status()).toBe(200);
  const refreshedMemberListResponse = await page.request.get(
    `${restUrl}groups/${testGroup.id}/members`,
    {
      headers: { 'X-WP-Nonce': nonce },
    },
  );
  const refreshedMemberList = await refreshedMemberListResponse.json();
  expect(
    refreshedMemberList.find((member: { id: number }) => member.id === otherMemberIds[0])
      .can_remove,
  ).toBe(false);
  await page.reload();
  await page.getByRole('button', { name: /Ausgeglichene anzeigen/ }).click();
  await page.locator('.group-option').filter({ hasText: groupName }).click();
  await expect(page.getByText('Zahlung ohne mich')).toBeVisible();
  await page.getByRole('button', { name: 'Meine', exact: true }).click();
  await expect(page.getByText('Zahlung ohne mich')).toHaveCount(0);
  await expect(page.getByText('Mobiles Abendessen')).toBeVisible();
  await page.getByRole('button', { name: 'Alle', exact: true }).click();
  await expect(page.getByText('Zahlung ohne mich')).toBeVisible();

  await page.getByRole('button', { name: 'Weitere Aktionen öffnen' }).click();
  await expect(page.getByRole('button', { name: 'Splitwise importieren' })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'WordPress-Konto' })).toBeVisible();
  await page.getByRole('button', { name: 'Weitere Aktionen schließen' }).click();
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/wp-admin/');
  await page.locator('#toplevel_page_splitpro-admin > a').click();
  await page.getByRole('link', { name: 'Splitwise-Import öffnen' }).click();
  await expect(page.getByRole('heading', { name: 'Splitwise-Backup importieren' })).toBeVisible();
  const importGroupId = Date.now();
  const importedPersonId = importGroupId + 4;
  const importedPersonName = `Manuell benanntes Mitglied ${importedPersonId}`;
  const importGroupName = `Ältere Testgruppe ${importGroupId}`;
  await page.getByLabel('Backup-Datei (JSON, maximal 20 MB)').setInputFiles({
    name: 'kleines-backup.json',
    mimeType: 'application/json',
    buffer: Buffer.from(
      JSON.stringify({
        user: { id: 123, first_name: 'E2E Owner' },
        groups: [
          {
            id: importGroupId,
            name: importGroupName,
            members: [
              {
                id: 123,
                first_name: 'E2E Owner',
                balance: [{ currency_code: 'USD', amount: '6.00' }],
              },
              {
                id: 456,
                first_name: 'Imported Person',
                balance: [{ currency_code: 'USD', amount: '-5.00' }],
              },
              { id: importedPersonId, balance: [{ currency_code: 'USD', amount: '-1.00' }] },
            ],
          },
          { id: 0, name: 'Ausgabe ohne Gruppe', members: [{ id: 123, balance: [] }] },
        ],
        friends: [
          { id: 456, first_name: 'Imported Person', email: 'unmatched@example.test' },
          { id: 1000, first_name: 'Historischer Beteiligter' },
        ],
        expenses: [
          {
            id: Date.now() + 1,
            group_id: importGroupId,
            date: '2026-01-15T12:00:00Z',
            cost: '5.00',
            currency_code: 'USD',
            repayments: [{ from: 456, to: 123, amount: '5.00' }],
          },
          {
            id: Date.now() + 2,
            group_id: importGroupId,
            date: '2026-01-16T12:00:00Z',
            cost: '1.00',
            currency_code: 'USD',
            repayments: [{ from: 123, to: importedPersonId, amount: '1.00' }],
          },
          {
            id: Date.now() + 3,
            group_id: importGroupId,
            date: '2026-01-17T12:00:00Z',
            cost: '2.00',
            currency_code: 'USD',
            repayments: [{ from: 1000, to: 123, amount: '2.00' }],
          },
        ],
      }),
    ),
  });
  await expect(
    page.getByRole('group', { name: /Personen in ausgewählten Gruppen \(4\)/ }),
  ).toBeVisible();
  await expect(page.getByRole('group', { name: /Gruppen importieren \(1\/1\)/ })).toBeVisible();
  await expect(page.locator('.import-group-row')).toContainText('Offen');
  await expect(page.locator('.import-group-row')).toHaveCount(1);
  await page.getByText('Saldenabweichung').click();
  await expect(page.getByText('Quelle', { exact: true })).toBeVisible();
  await expect(
    page.getByText(
      'Diese IDs kommen in Zahlungen der Gruppe vor, sind aber keine aktuellen Mitglieder. Sie werden als historische Beteiligte importiert, ohne der Gruppe beizutreten. Ordne sie einem Mitglied zu, wenn es dieselbe Person ist.',
    ),
  ).toBeVisible();
  await expect(page.getByText(/Zahlung\(en\) werden übersprungen/)).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Backup importieren' })).toBeDisabled();
  await page
    .getByLabel(`Splitwise-ID 1000 in ${importGroupName} zuordnen`)
    .selectOption(String(importedPersonId));
  await expect(page.getByText('Salden stimmen')).toBeVisible();
  await expect(page.getByText(/1 Zahlung\(en\) werden übersprungen/)).toHaveCount(0);
  await page.getByRole('checkbox', { name: importGroupName }).uncheck();
  await expect(
    page.getByRole('group', { name: /Personen in ausgewählten Gruppen \(0\)/ }),
  ).toBeVisible();
  await page.getByRole('checkbox', { name: importGroupName }).check();
  await expect(page.locator('#import-map-123')).toBeVisible();
  await expect(page.getByLabel('Anzeigename')).toHaveCount(1);
  await page.getByLabel('Anzeigename').fill(importedPersonName);
  const memberMappingOption = page
    .locator('#import-map-456 option')
    .filter({ hasText: memberEmail });
  await expect(memberMappingOption).toHaveCount(1);
  const memberMappingUserId = await memberMappingOption.getAttribute('value');
  if (!memberMappingUserId) {
    throw new Error('WordPress member account was not available in the import mapping options.');
  }
  await page.locator('#import-map-456').selectOption(memberMappingUserId);
  await page.getByRole('button', { name: 'Backup importieren' }).click();
  await expect(page.getByText(/Import abgeschlossen: 3 Zahlungen, 1 Gruppen/)).toBeVisible();

  await page.locator('.group-option').filter({ hasText: importGroupName }).click();
  await page.setViewportSize({ width: 320, height: 720 });
  await expect(page.getByRole('button', { name: 'Schulden begleichen' })).toBeVisible();
  const groupActionSizes = await page.locator('.group-actions').evaluate((actions) => {
    const settle = actions.querySelector('.group-settlement-button')!.getBoundingClientRect();
    const add = actions.querySelector('.add-button')!.getBoundingClientRect();
    return { settleWidth: settle.width, addWidth: add.width, settleHeight: settle.height };
  });
  expect(groupActionSizes.settleWidth).toBeLessThan(groupActionSizes.addWidth);
  expect(groupActionSizes.settleHeight).toBeGreaterThanOrEqual(44);
  await page.setViewportSize({ width: 1280, height: 900 });
  const foreignPayment = page.locator('.expense-row-trigger').filter({ hasText: '5,00 $' });
  await foreignPayment.click();
  const foreignDialog = page.locator('.payment-detail-modal');
  page.once('dialog', (dialog) => dialog.accept());
  await foreignDialog.getByRole('button', { name: 'In Euro umrechnen', exact: true }).click();
  await expect(foreignDialog.locator('.payment-detail-amount')).toHaveText('5,00 $');
  await expect(foreignDialog).toContainText('umgerechnet');
  await foreignDialog.getByRole('button', { name: 'Details schließen' }).click();
  const usdBalance = page.getByRole('button', { name: /schuldet 1,00 \$/ });
  await usdBalance.click();
  const usdMemberBalance = page
    .getByRole('dialog')
    .filter({ has: page.getByRole('button', { name: 'Ausgleichen' }) });
  await usdMemberBalance.getByRole('button', { name: 'Ausgleichen' }).click();
  const legacySettlement = page.getByRole('dialog', { name: 'Zahlung erfassen' });
  await expect(legacySettlement.getByLabel('Währung')).toHaveValue('USD');
  await expect(legacySettlement.getByLabel('Währung').locator('option')).toHaveCount(2);
  await legacySettlement.getByLabel('Währung').selectOption('EUR');
  await legacySettlement.getByLabel('Betrag').fill('0,10');
  await expect(legacySettlement).toContainText('umgerechnet');
  await legacySettlement.getByRole('button', { name: 'Ausgleich speichern' }).click();
  await expect(legacySettlement).toBeHidden();

  await page.getByRole('button', { name: 'Einstellungen' }).click();
  page.once('dialog', (dialog) => dialog.accept());
  await page.getByRole('button', { name: 'Alle in Euro umrechnen' }).click();
  await expect(page.getByText('3 Buchungen in Euro umgerechnet.')).toBeVisible();
  const importedGroup = (
    await (
      await page.request.get(`${restUrl}groups`, {
        headers: { 'X-WP-Nonce': nonce },
      })
    ).json()
  ).find((group: { name: string }) => group.name === importGroupName);
  const convertedExpenses = await (
    await page.request.get(`${restUrl}groups/${importedGroup.id}/expenses`, {
      headers: { 'X-WP-Nonce': nonce },
    })
  ).json();
  expect(convertedExpenses).toHaveLength(4);
  expect(
    convertedExpenses.every((expense: { currency: string }) => expense.currency === 'EUR'),
  ).toBe(true);
  const mappingPage = await page.context().newPage();
  try {
    await mappingPage.goto('/wp-admin/admin.php?page=splitpro-members');
    const importedRow = mappingPage.getByRole('row').filter({ hasText: importedPersonName });
    await importedRow.getByRole('link', { name: 'Konto zuordnen' }).click();
    await mappingPage.getByLabel('WordPress-Benutzername oder E-Mail').fill(memberEmail);
    await mappingPage.getByRole('checkbox', { name: /Das Konto übernimmt/ }).check();
    await mappingPage.getByRole('button', { name: 'Konto zuordnen' }).click();
    const assignmentNotice = mappingPage.locator('.notice-success').filter({
      hasText: 'Mitglied dem WordPress-Konto zugeordnet.',
    });
    await expect(assignmentNotice).toBeVisible();
    const assignedAccount = assignmentNotice.getByRole('link');
    await expect(assignedAccount).toHaveAttribute(
      'href',
      `#splitpro-member-${memberMappingUserId}`,
    );
    const assignedMemberRow = mappingPage.locator(`#splitpro-member-${memberMappingUserId}`);
    await expect(assignedMemberRow.getByRole('link')).toBeVisible();
    await expect(assignedMemberRow).not.toContainText('Kein WordPress-Konto');
    await expect(importedRow).toHaveCount(0);
    await mappingPage.reload();
    await expect(assignedMemberRow.getByRole('link')).toBeVisible();
    await expect(importedRow).toHaveCount(0);
  } finally {
    await mappingPage.close();
  }
  await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();

  // Both widths must be checked sequentially on the same live app page.
  // oxlint-disable no-await-in-loop
  for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
    { width: 320, height: 720 },
  ]) {
    await page.setViewportSize(viewport);
    const dimensions = await page.evaluate(() => ({
      bodyWidth: document.body.scrollWidth,
      viewportWidth: document.documentElement.clientWidth,
      overflowers: Array.from(document.querySelectorAll('body *'))
        .map((element) => ({
          element,
          rect: element.getBoundingClientRect(),
        }))
        .filter(({ rect }) => rect.right > document.documentElement.clientWidth + 1)
        .slice(0, 5)
        .map(({ element, rect }) => ({
          tag: element.tagName,
          className: typeof element.className === 'string' ? element.className : '',
          text: element.textContent?.trim().slice(0, 60),
          right: rect.right,
          fontSize: getComputedStyle(element).fontSize,
        })),
    }));
    expect(dimensions.bodyWidth, JSON.stringify(dimensions.overflowers)).toBeLessThanOrEqual(
      dimensions.viewportWidth,
    );
    await expect(page.getByRole('button', { name: /Ausgabe erfassen/ })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Mitglieder', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Einstellungen' }).click();
    await expect(page.getByRole('heading', { name: 'Gruppeneinstellungen' })).toBeVisible();
    await expect(page.locator('.expense-panel-heading')).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Mitglieder', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Zurück zur Gruppe' }).click();
  }
  // oxlint-enable no-await-in-loop

  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Gruppen', exact: true }).click();
  const hideSettledGroups = page.getByRole('button', { name: 'Ausgeglichene ausblenden' });
  if ((await hideSettledGroups.count()) > 0) {
    await hideSettledGroups.click();
  }
  await expect(groupSidebarRow).toHaveCount(0);
  const settledGroupToggle = page.getByRole('button', { name: /Ausgeglichene anzeigen/ });
  await expect(settledGroupToggle).toBeVisible();
  await settledGroupToggle.click();
  await expect(groupSidebarRow).toBeVisible();
  await page.getByRole('button', { name: 'Ausgeglichene ausblenden' }).click();
  await expect(groupSidebarRow).toHaveCount(0);
  await page.evaluate(() => localStorage.clear());
  await page.reload();
  await expect(page.locator('.workspace')).toHaveClass(/mobile-overview/);
  await expect(groupSidebarRow).toHaveCount(0);
  await expect(page.locator('.mobile-home-add-copy small')).toHaveCount(0);
  await expect(page.locator('.mobile-home-add-copy')).toHaveCSS('font-size', '16px');
  // Keep the summary compact across common phone widths as well as avoiding horizontal scroll.
  // oxlint-disable no-await-in-loop
  for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
    { width: 320, height: 720 },
  ]) {
    await page.setViewportSize(viewport);
    const balance = await page.locator('.personal-balance-strip').evaluate((element) => ({
      height: element.getBoundingClientRect().height,
      currencyRows: element.querySelector('.overall-balance-values')?.childElementCount ?? 1,
    }));
    expect(balance.height).toBeLessThanOrEqual(64 + 20 * Math.max(0, balance.currencyRows - 1));
    expect(
      await page.evaluate(() => document.body.scrollWidth <= document.documentElement.clientWidth),
    ).toBe(true);
  }
  // oxlint-enable no-await-in-loop

  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/wp-admin/');
  await expect(page.locator('#toplevel_page_splitpro-admin')).toBeVisible();
  await page.locator('#toplevel_page_splitpro-admin > a').click();
  await expect(page.getByRole('heading', { name: 'SplitPro', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'EZB-Wechselkurse' })).toBeVisible();
  await expect(page.getByText('Letzter erfolgreicher Abruf', { exact: true })).toBeVisible();
  await expect(page.getByText('Nächster geplanter WP-Cron-Lauf', { exact: true })).toBeVisible();

  await expect(
    page.getByRole('heading', { name: 'Datensicherung und Daten löschen' }),
  ).toBeVisible();
  const backupDownloadPromise = page
    .waitForEvent('download', { timeout: 10_000 })
    .catch(() => null);
  await page.getByRole('button', { name: 'Vollständiges JSON-Backup herunterladen' }).click();
  await expect(page.locator('#splitpro-backup-status')).toContainText(
    'Vollbackup erfolgreich erstellt',
  );
  const backupDownload = await backupDownloadPromise;
  if (!backupDownload) {
    throw new Error('The full JSON backup download was not triggered.');
  }
  const backupPath = await backupDownload.path();
  expect(backupPath).toBeTruthy();
  const backup = JSON.parse(await readFile(backupPath, 'utf8')) as {
    backup: {
      format: string;
      tables: {
        groups: Record<string, unknown>[];
        expense_attachments: Record<string, unknown>[];
        audit_log: Record<string, unknown>[];
        [table: string]: Record<string, unknown>[];
      };
      wordpress_users: Record<string, unknown>[];
      options: unknown[];
      user_meta: unknown[];
    };
  };
  expect(backup.backup.format).toBe('splitpro-full-backup-v1');
  expect(backup.backup.wordpress_users.length).toBeGreaterThan(0);
  expect(Array.isArray(backup.backup.tables.audit_log)).toBe(true);
  expect(Object.keys(backup.backup.tables).sort()).toEqual([
    'audit_log',
    'expense_attachments',
    'expense_notes',
    'expense_participants',
    'expense_payers',
    'expenses',
    'group_default_splits',
    'group_members',
    'groups',
    'imported_people',
  ]);
  expect(backup.backup.tables.groups.length).toBeGreaterThan(0);
  expect(
    backup.backup.tables.expense_attachments.some(
      (attachment) =>
        typeof attachment.file_data_base64 === 'string' && attachment.file_data_base64.length > 0,
    ),
  ).toBe(true);
  expect(backup.backup.options.length).toBeGreaterThan(0);
  await expect(page.locator('#splitpro-delete-button')).toBeEnabled();
  await page.locator('#splitpro-delete-all-form [name="backup_saved"]').check();
  await page.locator('#splitpro-delete-all-form [name="confirmation"]').fill('SPLITPRO LÖSCHEN');
  await page
    .locator('#splitpro-delete-all-form [name="current_password"]')
    .fill('not-the-password');
  page.once('dialog', (dialog) => void dialog.accept());
  const failedDeleteResponse = page.waitForResponse(
    (response) => response.url().includes('/wp-admin/admin-post.php') && response.status() === 400,
  );
  await page.locator('#splitpro-delete-button').click();
  await failedDeleteResponse;
  await page.goto('/?splitpro_app=1');
  await page.getByRole('button', { name: /Ausgeglichene anzeigen/ }).click();
  await expect(page.locator('.group-option').filter({ hasText: groupName })).toBeVisible();
  const postBackupGroupName = `Changed after backup ${Date.now()}`;
  await page.getByRole('button', { name: 'Gruppe erstellen' }).first().click();
  await page.getByLabel('Gruppenname').fill(postBackupGroupName);
  await page.locator('form.compact-form').getByRole('button', { name: 'Gruppe erstellen' }).click();
  await expect(page.locator('.page-heading')).toContainText(postBackupGroupName);
  await page.goto('/wp-admin/');
  await page.locator('#toplevel_page_splitpro-admin > a').click();
  await page.locator('#splitpro-delete-all-form [name="backup_saved"]').check();
  await page.locator('#splitpro-delete-all-form [name="confirmation"]').fill('SPLITPRO LÖSCHEN');
  await page.locator('#splitpro-delete-all-form [name="current_password"]').fill(password);
  page.once('dialog', (dialog) => void dialog.accept());
  const staleBackupResponse = page.waitForResponse(
    (response) => response.url().includes('/wp-admin/admin-post.php') && response.status() === 409,
  );
  await page.locator('#splitpro-delete-button').click();
  await staleBackupResponse;
  await page.goto('/?splitpro_app=1');
  await expect(
    page.locator('.group-option').filter({ hasText: postBackupGroupName }),
  ).toBeVisible();
  await page.goto('/wp-admin/');
  await page.locator('#toplevel_page_splitpro-admin > a').click();
  await page.getByRole('link', { name: 'Splitwise-Import öffnen' }).click();
  await expect(page.getByRole('heading', { name: 'Splitwise-Backup importieren' })).toBeVisible();
  await page.goto('/?splitpro_app=1');
  await page.getByRole('button', { name: /Ausgeglichene anzeigen/ }).click();
  await page.locator('.group-option').filter({ hasText: groupName }).click();
  await expect(page.getByRole('heading', { name: groupName })).toBeVisible();
  const deletablePayment = page
    .locator('.expense-month-group > ul > li')
    .filter({ hasText: 'Mobiles Abendessen' });
  await deletablePayment.locator('.expense-row-trigger').click();
  await page.getByRole('dialog').getByRole('button', { name: 'Zahlung löschen' }).click();
  const deleteDialog = page.getByRole('dialog', { name: 'Zahlung löschen' });
  const confirmDelete = deleteDialog.getByRole('button', { name: 'Zahlung löschen' });
  await expect(confirmDelete).toBeDisabled();
  await deleteDialog
    .getByLabel('Kommentar zum Löschen (Pflicht)')
    .fill('E2E-Test: Zahlung entfernen');
  await expect(confirmDelete).toBeEnabled();
  await confirmDelete.click();
  await expect(page.getByText('Zahlung gelöscht.')).toBeVisible();
  await expect(deletablePayment).toHaveCount(0);
});

test('group debt transfer preserves every combined personal balance', async ({ page }) => {
  const memberEmail = process.env.WP_TEST_MEMBER_EMAIL;
  const password = process.env.WP_TEST_PASSWORD;
  const adminLogin = process.env.WP_TEST_ADMIN_LOGIN ?? 'admin';
  if (!memberEmail || !password) {
    throw new Error(
      'Set WP_TEST_MEMBER_EMAIL and WP_TEST_PASSWORD for the local WordPress E2E test.',
    );
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/?splitpro_app=1');
  const loginUrl = await page
    .getByRole('link', { name: 'Bei WordPress anmelden' })
    .getAttribute('href');
  if (!loginUrl) {
    throw new Error('WordPress login URL was missing.');
  }
  await page.goto(loginUrl);
  await page.locator('#user_login').fill(adminLogin);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await expect(page.getByRole('heading', { name: 'Gruppen' })).toBeVisible();

  const { restUrl, nonce, adminId } = await page.evaluate(() => ({
    restUrl: window.splitproConfig.restUrl,
    nonce: window.splitproConfig.nonce,
    adminId: window.splitproConfig.currentUserId,
  }));
  const headers = { 'X-WP-Nonce': nonce };
  const suffix = Date.now();
  const sourceName = `Umschuldung Quelle ${suffix}`;
  const targetName = `Umschuldung Ziel ${suffix}`;
  let sourceId = 0;
  let targetId = 0;
  try {
    const sourceResponse = await page.request.post(`${restUrl}groups`, {
      headers,
      data: { name: sourceName, default_currency: 'EUR' },
    });
    expect(sourceResponse.ok()).toBe(true);
    sourceId = Number((await sourceResponse.json()).id);
    const targetResponse = await page.request.post(`${restUrl}groups`, {
      headers,
      data: { name: targetName, default_currency: 'EUR' },
    });
    expect(targetResponse.ok()).toBe(true);
    targetId = Number((await targetResponse.json()).id);
    const sourceMemberResponse = await page.request.post(`${restUrl}groups/${sourceId}/members`, {
      headers,
      data: { wordpress_user_email: memberEmail },
    });
    expect(sourceMemberResponse.ok()).toBe(true);
    const memberId = Number((await sourceMemberResponse.json()).user_id);
    await page.reload();
    await page.locator('.group-option').filter({ hasText: targetName }).click();
    await page.getByRole('button', { name: 'Einstellungen' }).click();
    const knownMembers = page.getByRole('searchbox', { name: 'Mitglieder nach Namen suchen' });
    const sourceMemberList = await page.request.get(`${restUrl}groups/${sourceId}/members`, {
      headers,
    });
    const sourceMemberName = (
      (await sourceMemberList.json()) as { id: number; display_name: string }[]
    ).find((member) => member.id === memberId)!.display_name;
    await knownMembers.fill(sourceMemberName);
    const knownMember = page.getByRole('checkbox', { name: sourceMemberName, exact: true });
    await expect(knownMember).toBeVisible();
    await knownMember.check();
    await page.getByRole('button', { name: 'Auswahl hinzufügen (1)' }).click();
    await expect(page.locator('.member-list')).toContainText(/splitpro-e2e-member/);
    const expenseResponse = await page.request.post(`${restUrl}groups/${sourceId}/expenses`, {
      headers,
      data: {
        name: 'Payment',
        currency: 'EUR',
        split_type: 'EXACT',
        paid_by: adminId,
        amount: '10000',
        participants: [
          { user_id: adminId, amount: '10000' },
          { user_id: memberId, amount: '-10000' },
        ],
      },
    });
    expect(expenseResponse.ok()).toBe(true);
    const [sourceMembersResponse, targetMembersResponse, sourceBalanceRowsResponse] =
      await Promise.all([
        page.request.get(`${restUrl}groups/${sourceId}/members`, { headers }),
        page.request.get(`${restUrl}groups/${targetId}/members`, { headers }),
        page.request.get(`${restUrl}groups/${sourceId}/balances`, { headers }),
      ]);
    const sourceMembers = (await sourceMembersResponse.json()) as { id: number }[];
    const targetMembers = (await targetMembersResponse.json()) as { id: number }[];
    const sourceBalances = (await sourceBalanceRowsResponse.json()) as {
      user_id: string;
      friend_id: string;
    }[];
    expect(sourceBalances).toHaveLength(1);
    const sourceMemberIds = new Set(sourceMembers.map((member) => member.id));
    const targetMemberIds = new Set(targetMembers.map((member) => member.id));
    expect(
      sourceBalances.every(
        (balance) =>
          sourceMemberIds.has(Number(balance.user_id)) &&
          sourceMemberIds.has(Number(balance.friend_id)) &&
          targetMemberIds.has(Number(balance.user_id)) &&
          targetMemberIds.has(Number(balance.friend_id)),
      ),
    ).toBe(true);
    const beforeResponse = await page.request.get(`${restUrl}me/group-balances`, { headers });
    expect(beforeResponse.ok()).toBe(true);
    const before = (await beforeResponse.json()) as { currency: string; amount: string }[];
    const totalByCurrency = (rows: { currency: string; amount: string }[]) => {
      const totals = new Map<string, bigint>();
      rows.forEach((row) => {
        totals.set(row.currency, (totals.get(row.currency) ?? 0n) + BigInt(row.amount));
      });
      return [...totals.entries()].sort(([left], [right]) => left.localeCompare(right));
    };

    await page.reload();
    await page.locator('.group-option').filter({ hasText: sourceName }).click();
    await page.getByRole('button', { name: 'Schulden begleichen' }).click();
    const groupSettlement = page.getByRole('dialog', { name: 'Zahlung erfassen' });
    await expect(groupSettlement.getByLabel('Wer bezahlt?')).toHaveValue(String(memberId));
    await expect(groupSettlement.getByLabel('Wer erhält das Geld?')).toHaveValue(String(adminId));
    await expect(groupSettlement.locator('#settlement-amount')).toHaveValue('100,00');
    await groupSettlement.getByRole('button', { name: 'Dialog schließen' }).click();

    const importedTitleRow = page.locator('.expense-row-trigger').filter({
      has: page.getByText('Ausgabe', { exact: true }),
    });
    await expect(importedTitleRow).toBeVisible();
    await expect(importedTitleRow.locator('.expense-type-icon')).toHaveCount(0);
    await importedTitleRow.click();
    await expect(page.getByRole('dialog', { name: 'Ausgabe', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Details schließen' }).click();
    const balanceTrigger = page.getByRole('button', { name: /Bilanz ansehen/ });
    const balanceDialog = page.getByRole('dialog', { name: 'Gruppenbilanz', exact: true });
    await balanceTrigger.click();
    await balanceDialog
      .getByRole('button', { name: `Umschulden in Gruppe: ${targetName}` })
      .click();
    const confirmation = page.getByRole('dialog', { name: 'Umschuldung bestätigen' });
    await expect(confirmation).toContainText('persönlichen Gesamtbilanzen bleiben unverändert');
    await page.getByRole('button', { name: 'Umschuldung durchführen' }).click();
    await expect(
      page.getByText(new RegExp(`Umschuldung nach „${targetName}“ gespeichert`)),
    ).toBeVisible();
    await balanceTrigger.click();
    await expect(balanceDialog).toContainText('Alles ausgeglichen.');
    await balanceDialog.getByRole('button', { name: 'Dialog schließen' }).click();
    await page
      .locator('.expense-row-trigger')
      .filter({ hasText: `Umschuldung: ${sourceName}` })
      .click();
    const mirrorDialog = page.getByRole('dialog', { name: /Umschuldung:/ });
    await mirrorDialog
      .getByRole('button', { name: `Spiegelzahlung in ${targetName} öffnen` })
      .click();
    await expect(page.getByRole('heading', { name: targetName, exact: true })).toBeVisible();
    await expect(mirrorDialog.locator('.payment-detail-amount')).toHaveText('100,00 €');
    await mirrorDialog
      .getByRole('button', { name: `Spiegelzahlung in ${sourceName} öffnen` })
      .click();
    await expect(page.getByRole('heading', { name: sourceName, exact: true })).toBeVisible();
    await mirrorDialog.getByRole('button', { name: 'Details schließen' }).click();

    const sourceBalancesResponse = await page.request.get(`${restUrl}groups/${sourceId}/balances`, {
      headers,
    });
    const targetBalancesResponse = await page.request.get(`${restUrl}groups/${targetId}/balances`, {
      headers,
    });
    const afterResponse = await page.request.get(`${restUrl}me/group-balances`, { headers });
    expect(sourceBalancesResponse.ok()).toBe(true);
    expect(targetBalancesResponse.ok()).toBe(true);
    expect(afterResponse.ok()).toBe(true);
    expect(await sourceBalancesResponse.json()).toEqual([]);
    expect((await targetBalancesResponse.json()).length).toBeGreaterThan(0);
    const after = (await afterResponse.json()) as { currency: string; amount: string }[];
    expect(totalByCurrency(after)).toEqual(totalByCurrency(before));

    await page.getByRole('link', { name: 'SplitPro Startseite' }).click();
    const globalActivity = page.getByRole('region', { name: 'Aktivität', exact: true });
    const combinedTransfer = globalActivity
      .locator('li')
      .filter({ hasText: sourceName })
      .filter({ hasText: targetName });
    await expect(combinedTransfer).toHaveCount(1);
    await expect(combinedTransfer).toContainText('Umschuldung');
    const bookedAt = await combinedTransfer.locator('time').getAttribute('dateTime');
    await globalActivity.getByRole('button', { name: 'Protokoll', exact: true }).click();
    await expect(combinedTransfer).toHaveCount(1);
    await expect(combinedTransfer.locator('time')).toHaveAttribute('dateTime', bookedAt!);
    await combinedTransfer.getByRole('button', { name: targetName, exact: true }).click();
    await expect(page.getByRole('heading', { name: targetName })).toBeVisible();
  } finally {
    await Promise.all(
      [sourceId, targetId]
        .filter((id) => id > 0)
        .map(async (groupId) => {
          const expenseResponse = await page.request.get(`${restUrl}groups/${groupId}/expenses`, {
            headers,
          });
          if (expenseResponse.ok()) {
            const expenses = (await expenseResponse.json()) as { id: string }[];
            await Promise.all(
              expenses.map((expense) =>
                page.request.delete(`${restUrl}groups/${groupId}/expenses/${expense.id}`, {
                  headers,
                }),
              ),
            );
          }
          await page.request.delete(`${restUrl}groups/${groupId}`, { headers });
        }),
    );
  }
});

test('iOS Home Screen installation hint is hidden inside the installed app', async ({
  browser,
}) => {
  const adminLogin = process.env.WP_TEST_ADMIN_LOGIN ?? 'admin';
  const password = process.env.WP_TEST_PASSWORD;
  if (!password) {
    throw new Error('Set WP_TEST_PASSWORD for the local WordPress E2E test.');
  }
  const context = await browser.newContext({
    userAgent:
      'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1',
    viewport: { width: 390, height: 844 },
  });
  const page = await context.newPage();
  await page.goto('/?splitpro_app=1');
  const loginUrl = await page
    .getByRole('link', { name: 'Bei WordPress anmelden' })
    .getAttribute('href');
  expect(loginUrl).toBeTruthy();
  await page.goto(loginUrl!);
  await page.locator('#user_login').fill(adminLogin);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await expect(page.getByRole('heading', { name: 'Gruppen' })).toBeVisible();
  await expect(page.getByLabel('SplitPro auf dem Home-Bildschirm installieren')).toContainText(
    'Zum Home-Bildschirm',
  );
  await page.getByRole('button', { name: 'Installationshinweis schließen' }).click();
  await expect(page.getByLabel('SplitPro auf dem Home-Bildschirm installieren')).toHaveCount(0);
  await page.reload();
  await expect(page.getByLabel('SplitPro auf dem Home-Bildschirm installieren')).toHaveCount(0);
  await page.evaluate(() => localStorage.removeItem('splitpro-install-hint-dismissed'));
  await page.reload();
  await expect(page.getByLabel('SplitPro auf dem Home-Bildschirm installieren')).toBeVisible();

  await context.addInitScript(() => {
    Object.defineProperty(navigator, 'standalone', { value: true });
  });
  await page.reload();
  await expect(page.getByLabel('SplitPro auf dem Home-Bildschirm installieren')).toHaveCount(0);
  await context.close();
});

test('the mobile app follows English and French browser settings', async ({ browser }) => {
  for (const [locale, lang, heading] of [
    ['en-GB', 'en', 'Sign in to WordPress'],
    ['fr-CA', 'fr', 'Connectez-vous à WordPress'],
  ] as const) {
    // eslint-disable-next-line no-await-in-loop -- Keep each browser context isolated.
    const context = await browser.newContext({ locale, viewport: { width: 320, height: 720 } });
    try {
      // eslint-disable-next-line no-await-in-loop
      const page = await context.newPage();
      // eslint-disable-next-line no-await-in-loop
      await page.goto('/?splitpro_app=1');
      // eslint-disable-next-line no-await-in-loop
      await expect(page.getByRole('heading', { name: heading })).toBeVisible();
      // eslint-disable-next-line no-await-in-loop
      await expect(page.locator('html')).toHaveAttribute('lang', lang);
    } finally {
      // eslint-disable-next-line no-await-in-loop
      await context.close();
    }
  }
});
