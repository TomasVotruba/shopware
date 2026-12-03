/**
 * @sw-package framework
 *
 * The units of the base and the head commit side by side, as the rules compare them. A unit that only one commit
 * has stands beside nothing. So a rule about the names all units share still sees what a removed unit took with
 * it, and what a new one brings.
 */
import { FLAG_STATES, perState } from '../model/flag-states';
import type { FlagState } from '../model/flag-states';
import { SHARED_NAME_KINDS } from '../model/members';
import type { Member, SharedNameKind } from '../model/members';
import type { MarkerSources } from './announcements';
import { membersOfAllUnits } from './facts/member-facts';
import type { MembersByKind, MembersOfAllUnits } from './facts/member-facts';
import { factsOf } from './facts/unit-facts';
import type { ChangedFacts, UnitFacts } from './facts/unit-facts';
import type { CheckedUnit, Units } from './units';

/** @private */
export type UnitStates = Record<'both' | 'either' | 'gone' | 'added', FlagState[]>;

/**
 * @private
 *
 * One unit at both commits, with its facts in each flag state.
 *
 * - `unit`: the unit at the head commit, or at the base commit when the head has none.
 * - `wasPrivate`: a unit that was private at the base commit never was public API, and a new private one is none.
 * - `states`: the flag states by which of the commits has the unit in them.
 * - `markers`: the markers of the unit as a whole.
 */
export interface ComparedUnit extends ChangedFacts {
    unit: CheckedUnit;
    wasPrivate: boolean;
    states: UnitStates;
    markers: MarkerSources;
}

const NO_FACTS = factsOf({ members: [], notes: [], sections: {} });

function inAllUnits(units: Units): Record<FlagState, MembersOfAllUnits> {
    return perState((state) =>
        membersOfAllUnits([...units.values()].map(({ facts, visibility }) => ({ facts: facts[state], visibility }))),
    );
}

/** Under a name that all units share, a unit reaches what plugin code finds, and besides that only what it holds itself. */
function reachableBy(own: MembersByKind, shared: MembersOfAllUnits): MembersByKind {
    const underSharedName = <Kind extends SharedNameKind>(kind: Kind): ReadonlyMap<string, Member<Kind>[]> =>
        new Map<string, Member<Kind>[]>([...own[kind], ...shared[kind]]);
    const underSharedNames = Object.fromEntries(SHARED_NAME_KINDS.map((kind) => [kind, underSharedName(kind)]));

    return { ...own, ...(underSharedNames as MembersOfAllUnits) };
}

function factsAt(unit: CheckedUnit | undefined, shared: Record<FlagState, MembersOfAllUnits>): Record<FlagState, UnitFacts> {
    const own = unit?.facts ?? NO_FACTS;

    return perState((state) => ({ ...own[state], reachable: reachableBy(own[state].members, shared[state]) }));
}

/**
 * @private
 *
 * The markers of a unit as a whole, at both commits.
 */
export function unitMarkers(base: CheckedUnit | undefined, head: CheckedUnit | undefined): MarkerSources {
    return { base: () => base?.markers ?? [], head: head?.markers ?? [] };
}

function existsIn(unit: CheckedUnit | undefined, state: FlagState): boolean {
    return unit?.states[state] === true;
}

/**
 * @private
 *
 * The flag states of a unit by where it exists: at both commits, at one of them, only at the base commit, which
 * lost it with the change, and only at the head commit.
 */
export function unitStates(base: CheckedUnit | undefined, head: CheckedUnit | undefined): UnitStates {
    const where = (matches: (atBase: boolean, atHead: boolean) => boolean): FlagState[] =>
        FLAG_STATES.filter((state) => matches(existsIn(base, state), existsIn(head, state)));

    return {
        both: where((atBase, atHead) => atBase && atHead),
        either: where((atBase, atHead) => atBase || atHead),
        gone: where((atBase, atHead) => atBase && !atHead),
        added: where((atBase, atHead) => atHead && !atBase),
    };
}

/**
 * @private
 *
 * Every unit of one of the commits, beside itself at the other one.
 */
export function comparedUnits(base: Units, head: Units): ComparedUnit[] {
    const sharedAtBase = inAllUnits(base);
    const sharedAtHead = inAllUnits(head);

    return [...new Map([...base, ...head]).values()].map((unit) => {
        const before = base.get(unit.id);
        const after = head.get(unit.id);

        return {
            unit,
            wasPrivate: (before ?? unit).visibility === 'private',
            states: unitStates(before, after),
            markers: unitMarkers(before, after),
            baseFacts: factsAt(before, sharedAtBase),
            headFacts: factsAt(after, sharedAtHead),
        };
    });
}
