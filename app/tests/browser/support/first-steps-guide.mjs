import { expect } from './isolated-test.mjs';

export async function openFirstStepsGuide(page) {
    const guide = page.locator('.first-steps-popup-enhanced');
    const arrow = guide.locator(':scope > summary');
    await expect(arrow).toBeVisible();
    if (!(await guide.evaluate(element => element.open))) {
        await arrow.press('Enter');
    }
    await expect(guide.locator('[data-first-steps-guide-fragment]')).toBeVisible();
    return guide;
}
