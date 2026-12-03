import { Controller } from '@hotwired/stimulus'
import { visit } from '@hotwired/turbo'

const STATUS_INTERVAL_MS = 60_000
// Server and client round to whole seconds at slightly different moments
const TOLERANCE_SECONDS = 5
const DELTA_CLASSES = ['tt-delta-neg', 'tt-delta-zero', 'tt-delta-pos']

/*
 * Keeps the dashboard figures counting while a timer runs (only rendered then). Every value is worked out from
 * timestamps — today's worked time at render plus the time elapsed since — instead of adding up ticks, so it is right
 * again the moment a throttled background tab becomes visible. The server stays authoritative: each figure carries
 * its value without today's net time (data-live-base), the page reloads at the user's local midnight, and the status
 * endpoint (on connect, every minute and when the tab becomes visible) corrects the clock and triggers a reload when
 * the timer was stopped, replaced or edited elsewhere (another tab, the API, MCP).
 */
export default class extends Controller {
    static values = {
        entryId: Number,
        startedAt: Number,  // start of the running entry, Unix ms
        renderedAt: Number, // server time at render, Unix ms
        dayEndsAt: Number,  // the user's next local midnight, Unix ms
        todayRaw: Number,   // today's worked seconds at render, before the auto-pause
        breakRule: Array,   // TimeTrackingCalculator::breakRule(): [{afterSeconds, pauseMinutes}], longest first
        statusUrl: String,
    }

    static targets = ['figure']

    connect() {
        this.connected = true
        this.reloading = false
        this.dayEnded = false
        // Server time minus client time, until the first status answer measures it: the page may be older than it looks
        // (Turbo prefetch, a tab restored from the browser cache)
        this.offset = this.renderedAtValue - Date.now()
        this.onVisibilityChange = () => this.visibilityChanged()
        document.addEventListener('visibilitychange', this.onVisibilityChange)
        // While a form is being sent (e.g. Stop) and its redirect loads, that visit replaces the page: a reload now
        // would cancel it and lose its flash message. A failed submission leaves the page as it is: check again
        this.submitting = false
        this.onSubmitStart = () => { this.submitting = true }
        this.onSubmitEnd = (event) => { this.submitting = event.detail.success }
        document.addEventListener('turbo:submit-start', this.onSubmitStart)
        document.addEventListener('turbo:submit-end', this.onSubmitEnd)
        this.resume()
        this.checkStatus()
    }

    disconnect() {
        this.connected = false
        this.pause()
        document.removeEventListener('visibilitychange', this.onVisibilityChange)
        document.removeEventListener('turbo:submit-start', this.onSubmitStart)
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd)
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
        if (document.hidden || this.reloading) {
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
        // At midnight a new day begins: reload once the server answers (checkStatus()), so an offline tab keeps the
        // dashboard instead of an error page; until then the figures stop at the end of the day
        if (now >= this.dayEndsAtValue && !this.dayEnded) {
            this.dayEnded = true
            this.checkStatus()
        }

        const todayNet = this.applyBreakRule(this.todayRawAt(Math.min(now, this.dayEndsAtValue)))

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

    // Today's raw seconds at the server time `now`; a start ahead of render only counts from then on
    todayRawAt(now) {
        const countingSince = Math.max(this.renderedAtValue, this.startedAtValue)
        return this.todayRawValue + Math.max(0, Math.floor((now - countingSince) / 1000))
    }

    // Mirrors TimeTrackingCalculator::applyDailyBreakRuleSeconds()
    applyBreakRule(seconds) {
        const step = this.breakRuleValue.find(({ afterSeconds }) => seconds > afterSeconds)
        return step ? Math.max(0, seconds - step.pauseMinutes * 60) : seconds
    }

    async checkStatus() {
        let status
        const sentAt = Date.now()
        try {
            const response = await fetch(this.statusUrlValue, {
                // XMLHttpRequest: logged out, Symfony must not remember this URL as the page to open after login
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                redirect: 'error', // logged out: no login page instead of JSON
            })
            if (!response.ok) {
                return
            }
            status = await response.json()
        } catch {
            // Offline or logged out: keep counting, check again later
            return
        }
        if (!this.connected || this.reloading || this.submitting) {
            return
        }

        this.offset = status.now - (sentAt + Date.now()) / 2
        const changed = status.now >= this.dayEndsAtValue
            || status.entryId !== this.entryIdValue
            || JSON.stringify(status.breakRule) !== JSON.stringify(this.breakRuleValue)
            || Math.abs(this.todayRawAt(status.now) - status.todayRawSeconds) > TOLERANCE_SECONDS
        if (changed) {
            this.reload()
        } else if (!document.hidden) {
            this.render()
        }
    }

    reload() {
        this.reloading = true
        this.pause()
        // Keep the scroll position for this reload only: after Start/Stop the page still scrolls up to the flash message
        visit(window.location.href, { action: 'replace', refresh: { scroll: 'preserve' } })
    }
}

// Mirrors TimeTrackingCalculator::formatSeconds(): H:MM, minutes rounded down
function formatSeconds(seconds) {
    const minutes = Math.floor(seconds / 60)
    return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`
}
