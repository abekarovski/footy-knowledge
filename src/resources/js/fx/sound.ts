import { useSettings } from '../stores/settings';

// Synthesised sounds on one Web Audio context: oscillator + gain envelopes, no files. The AudioContext is created
// on the first play after the Sound switch is on, never at import and never while the switch is off. Silent where
// there is no AudioContext.
// The chime is the one sound no gesture of the player starts (a notification arriving). A browser keeps a context
// suspended until the player has acted on the page, and notes scheduled on a suspended context all play at once when
// it resumes: so the chime plays only on a running context, and is skipped (not scheduled) otherwise. Before any
// gesture it creates no context either.

export type SoundName = 'tap' | 'right' | 'wrong' | 'points' | 'round' | 'final' | 'chime';

/** [frequency Hz, start s, length s] per note; `wave` is the oscillator type, `gain` the peak. */
interface Sound {
    wave: OscillatorType;
    gain: number;
    notes: [number, number, number][];
}

const SOUNDS: Record<SoundName, Sound> = {
    tap: { wave: 'triangle', gain: 0.12, notes: [[660, 0, 0.05]] },
    right: { wave: 'sine', gain: 0.2, notes: [[660, 0, 0.1], [880, 0.09, 0.16]] },
    wrong: { wave: 'sawtooth', gain: 0.1, notes: [[200, 0, 0.14], [150, 0.12, 0.2]] },
    points: { wave: 'triangle', gain: 0.16, notes: [[784, 0, 0.08], [988, 0.07, 0.12]] },
    round: { wave: 'sine', gain: 0.2, notes: [[523, 0, 0.12], [659, 0.11, 0.12], [784, 0.22, 0.24]] },
    final: { wave: 'triangle', gain: 0.2, notes: [[523, 0, 0.14], [659, 0.13, 0.14], [784, 0.26, 0.14], [1047, 0.39, 0.5]] },
    // A new notification (stores/notifications.ts). The e2e tests tell it apart by its 1319 Hz note (support.ts chimes).
    chime: { wave: 'sine', gain: 0.16, notes: [[1319, 0, 0.12], [1760, 0.1, 0.22]] },
};

/** Sounds no gesture of the player starts: played only on a running context, skipped otherwise. */
const UNPROMPTED: ReadonlySet<SoundName> = new Set<SoundName>(['chime']);

let ctx: AudioContext | null = null;

/** Whether the player has acted on the page (`navigator.userActivation`); false where the browser cannot tell. */
function hasBeenActive(): boolean {
    const activation = (navigator as Navigator & { userActivation?: { hasBeenActive: boolean } }).userActivation;
    return activation?.hasBeenActive ?? false;
}

/** Safari and old browsers keep the prefixed name; null where Web Audio is missing. */
function create(): AudioContext | null {
    const w = window as unknown as { AudioContext?: typeof AudioContext; webkitAudioContext?: typeof AudioContext };
    const Ctor = w.AudioContext ?? w.webkitAudioContext;
    if (!Ctor) return null;
    try {
        const made = new Ctor();
        // A browser starts a context suspended until the player has acted on the page; resume on the next gesture.
        const resume = (): void => {
            if (made.state === 'suspended') void made.resume().catch(() => undefined);
        };
        for (const type of ['pointerdown', 'keydown']) window.addEventListener(type, resume, { passive: true });
        return made;
    } catch {
        return null;
    }
}

export function play(name: SoundName): void {
    try {
        if (!useSettings().sound) return;
        if (UNPROMPTED.has(name)) {
            if (!ctx && !hasBeenActive()) return;
            ctx ??= create();
            if (ctx?.state !== 'running') return;
        } else {
            ctx ??= create();
            if (!ctx) return;
            if (ctx.state === 'suspended') void ctx.resume().catch(() => undefined);
        }
        const sound = SOUNDS[name];
        const at = ctx.currentTime;
        for (const [freq, start, length] of sound.notes) {
            const osc = ctx.createOscillator();
            const amp = ctx.createGain();
            osc.type = sound.wave;
            osc.frequency.value = freq;
            amp.gain.setValueAtTime(0.0001, at + start);
            amp.gain.exponentialRampToValueAtTime(sound.gain, at + start + 0.01);
            amp.gain.exponentialRampToValueAtTime(0.0001, at + start + length);
            osc.connect(amp).connect(ctx.destination);
            osc.start(at + start);
            osc.stop(at + start + length + 0.02);
        }
    } catch {
        // Sound is a nicety: never let it break a move.
    }
}
