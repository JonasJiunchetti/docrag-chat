import { defineConfig, devices } from '@playwright/test'
import { baseURL } from './support/app'

// The journeys run inside the compose network against nginx serving the built SPA (docker-compose.e2e.yml).
export default defineConfig({
  testDir: './tests',
  // The journeys share one database and one library, so they run one after another.
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
})
