import { expect, test } from '@playwright/test'
import { employee } from '../support/accounts'
import { logIn } from '../support/app'

test('J1 login: wrong password, right password, reload, log out', async ({
  page,
}) => {
  await page.goto('/login')
  await page.getByLabel('Email').fill(employee.email)
  await page.getByLabel('Password').fill('not-the-password')
  await page.getByRole('button', { name: 'Log in' }).click()
  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible()

  await logIn(page, employee)
  await expect(page.getByText(employee.name)).toBeVisible()

  // The session cookie and /api/me survive a reload.
  await page.reload()
  await expect(
    page.getByRole('heading', { name: 'Chat', exact: true }),
  ).toBeVisible()
  await expect(page.getByText(employee.name)).toBeVisible()

  await page.getByRole('button', { name: 'Log out' }).click()
  await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible()
  await expect(page).toHaveURL(/\/login$/)
})
