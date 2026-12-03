import { Controller } from '@hotwired/stimulus'
import { visit } from '@hotwired/turbo'

const STATUS_INTERVAL_MS = 60_000
const DELTA_CLASSES = ['tt-delta-neg', 'tt-delta-zero', 'tt-delta-pos']

/*
 * Keeps the dashboard figures counting while a timer runs (only rendered then). Every value is worked out from
 * timestamps — today's worked time at render plus the time elapsed since — instead of adding up ticks, so it is right
 * again the moment a throttled background tab becomes visible. The server stays authoritative: each figure carries
 * its value without today's net time (data-live-base), the page reloads at the user's local midnight and as soon as
 * the timer was stopped or replaced elsewhere (another tab, the API, MCP).
 */
export default class extends Controller {
    static values = {
        entryId: Number,
        renderedAt: Number, // server time at render, Unix ms
        dayEndsAt: Number,  // the user's next local midnight, Unix ms
        todayRaw: Number,   // today's worked seconds at render, before the auto-pause
        pauseSix: Number,
        pauseNine: Number,
        statusUrl: String,
    }

    static targets = ['figure']

    connect() {
        // Server time minus client time: a wrong client clock does not matter
        this.offset = this.renderedAtValue - Date.now()
        this.onVisibilityChange = () => this.visibilityChanged()
        document.addEventListener('visibilitychange', this.onVisibilityChange)
        this.resume()
    }

    disconnect() {
        this.pause()
        document.removeEventListener('visibilitychange', this.onVisibilityChange)
    }

    visibilityChanged() {
        if (document.hidden) {
            this.pause()
            return
        }
        this.resume()
        this.checkStatus()
    }

    resume() {
        this.pause()
        if (document.hidden) {
            return
        }
        this.render()
        this.tick = setInterval(() => this.render(), 1000)
        this.poll = setInterval(() => this.checkStatus(), STATUS_INTERVAL_MS)
    }

    pause() {
        clearInterval(this.tick)
        clearInterval(this.poll)
    }

    render() {
        const now = Date.now() + this.offset
        if (now >= this.dayEndsAtValue) {
            this.reload()
            return
        }

        const elapsed = Math.max(0, Math.floor((now - this.renderedAtValue) / 1000))
        const todayNet = this.applyBreakRule(this.todayRawValue + elapsed)

        for (const figure of this.figureTargets) {
            const seconds = Number(figure.dataset.liveBase) + todayNet
            if (!('liveSigned' in figure.dataset)) {
                figure.textContent = formatSeconds(seconds)
                continue
            }
            figure.textContent = (seconds < 0 ? '-' : '+') + formatSeconds(Math.abs(seconds))
            figure.classList.remove(...DELTA_CLASSES)
            figure.classList.add(seconds < 0 ? 'tt-delta-neg' : seconds > 0 ? 'tt-delta-pos' : 'tt-delta-zero')
        }
    }

    // Mirrors TimeTrackingCalculator::applyDailyBreakRuleSeconds()
    applyBreakRule(seconds) {
        if (seconds > 9 * 3600) {
            return Math.max(0, seconds - this.pauseNineValue * 60)
        }
        if (seconds > 6 * 3600) {
            return Math.max(0, seconds - this.pauseSixValue * 60)
        }
        return seconds
    }

    async checkStatus() {
        try {
            const response = await fetch(this.statusUrlValue, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                redirect: 'error', // logged out: no login page instead of JSON
            })
            if (!response.ok) {
                return
            }
            const { entryId } = await response.json()
            if (entryId !== this.entryIdValue) {
                this.reload()
            }
        } catch {
            // Offline or logged out: keep counting, check again later
        }
    }

    reload() {
        this.pause()
        visit(window.location.href, { action: 'replace' })
    }
}

// Mirrors TimeTrackingCalculator::formatSeconds(): H:MM, minutes rounded down
function formatSeconds(seconds) {
    const minutes = Math.floor(seconds / 60)
    return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`
}
