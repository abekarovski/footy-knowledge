import { onBeforeUnmount, shallowRef, watchEffect, type ShallowRef } from 'vue';
import type { RoundKey } from '../types';

// What "Report a problem" files a report about. The board on screen says it (useReportSubject), the match shell's
// HUD button opens components/ReportProblem with it. One board is on screen at a time; a board that unmounts takes
// its subject with it, unless the next board has already put its own.

/** One thing a report can be about: the target the API files it under, how the form names it, the option's label. */
export interface ReportChoice {
    target: string;
    about: string;
    label: string;
}

export interface ReportSubject {
    round: RoundKey;
    /** What the API files the report under ("round", "q:3", "word:CHELSEA"). */
    target: string;
    /** How the form names it: "this round", "question 3", "the word CHELSEA". */
    about: string;
    /** false: nothing on screen to report right now (the button keeps its place, hidden; an open form stays). */
    available?: boolean;
    /** Two or more: the form asks which one the report is about (the first is picked) instead of target. */
    choices?: ReportChoice[];
}

const subject = shallowRef<ReportSubject | null>(null);

/** The subject of the board on screen, null when there is none (Full Time). */
export function reportSubject(): Readonly<ShallowRef<ReportSubject | null>> {
    return subject;
}

/** Puts the calling board's subject up while it is mounted, kept current with `get`. */
export function useReportSubject(get: () => ReportSubject): void {
    let mine: ReportSubject | null = null;
    watchEffect(() => {
        mine = get();
        subject.value = mine;
    });
    onBeforeUnmount(() => {
        if (subject.value === mine) subject.value = null;
    });
}
