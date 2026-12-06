// The default layout fits every panel in the window, with Comments off, and
// a layout saved on the old 50px grid is set aside rather than stretched.
const { test } = require("@playwright/test");
const { login, expect } = require("./helpers");

async function panelBoxes(page) {
	return page.evaluate(() => $(".gridster > ul > li.gridWidget:visible").map(function() {
		const r = this.getBoundingClientRect();
		return { id: this.id, left: r.left, top: r.top, right: r.right, bottom: r.bottom };
	}).get());
}

function overlaps(a, b) {
	return a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1;
}

for (const size of [{ width: 1440, height: 900 }, { width: 1920, height: 1080 }]) {
	test(`the default layout fits a ${size.width}x${size.height} window`, async ({ page }) => {
		await page.setViewportSize(size);
		await page.addInitScript(() => {
			// An old saved layout, from before the fitted grid.
			localStorage.setItem("tripwire_options", JSON.stringify({ grid: [{ id: "chainWidget", col: 1, row: 7, size_x: 21, size_y: 8 }] }));
		});
		await login(page, "Perimeter");
		await page.evaluate(() => { options.panels = {}; layout.rebuild(); });

		const boxes = await panelBoxes(page);
		expect(boxes.map((b) => b.id)).not.toContain("notesWidget");
		expect(boxes).toHaveLength(8);
		for (const b of boxes) {
			expect(b.left, b.id).toBeGreaterThanOrEqual(0);
			expect(b.right, b.id).toBeLessThanOrEqual(size.width);
			expect(b.bottom, b.id).toBeLessThanOrEqual(size.height);
		}
		for (let i = 0; i < boxes.length; i++) {
			for (let j = i + 1; j < boxes.length; j++) {
				expect(overlaps(boxes[i], boxes[j]), boxes[i].id + " / " + boxes[j].id).toBe(false);
			}
		}
	});
}

test("Comments can be shown again from the layout menu", async ({ page }) => {
	await login(page, "Perimeter");
	await page.evaluate(() => { options.panels = {}; layout.rebuild(); });
	await page.click("#layout");
	await page.locator("#layout-menu label", { hasText: "Comments" }).locator("input").check();
	await expect(page.locator("#notesWidget")).toBeVisible();
	await page.click("#layout-reset");
	await expect(page.locator("#notesWidget")).toBeHidden();
	await page.click("#layout");
});
