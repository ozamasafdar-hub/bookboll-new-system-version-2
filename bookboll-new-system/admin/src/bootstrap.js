import { primeStartupSession } from './lib/startupSession.js'

// Start the normal server session check while Vue and the workspace download.
primeStartupSession()
import('./main.js')
