// The props contract of the pages of a call (plan-WP-16, 16a), and every answer of its addresses. Tests\Support\CallPagesContract is
// its reader; each page test compares what the server really sends with the type of this file.
//
// Rules every type below follows (as in types/booking-pages.d.ts):
// - Every exported type is one object or one list of quoted words, so a test can read every field.
// - Every field says Why the page needs it, Who sees it, and the Basis (a decision "D6" of plan-WP-16). Who, in these words:
//     side   = the patient, a manager of their family, a caregiver whose link holds `consults`;
//     guest  = somebody who came with a code, in this one call only;
//     doctor = the doctor of this consult, approved and in date;
//     all    = the three of them. Anybody else gets a 404 and no props.
// - A guest never gets an id of the person or of the booking: their addresses name the consult alone.
// - An address arrives as a prop, or it is null and the button is not shown. A page never builds one.
// - A moment is ISO 8601 in UTC. The server says `now` with every state; clocks on the page run by it, never by the phone.
// - The page never says by itself that somebody is there, that the two may hear each other, or that the call has ended: the state says
//   it. `consult.*` on the live channel only means "ask again"; the page asks every 10 seconds anyway.
// - Every write is `requestJson` (kit/admin/request-json.ts), never a visit: a visit would take the page, and the room with it.
// - Errors are problem+json with `code` = the word of `call_errors`; a 422 names its field.
// - Names are the names somebody gave, or null.

/** CallRole of the server; the word is `call.role.<value>`. */
export type CallRole =
    | 'patient'
    | 'guardian'
    | 'caregiver'
    | 'family_adult'
    | 'health_worker'
    | 'invitee'
    | 'doctor';

/** ConsultStatus; the word is `call.status.<value>`. */
export type CallStatus =
    | 'pending_payment'
    | 'waiting'
    | 'in_progress'
    | 'interrupted'
    | 'ended'
    | 'closed'
    | 'cancelled';

/** The first thing that is missing before the two can hear each other; the word is `call.waits.<value>`. */
export type CallWaitsFor =
    | 'doctor'
    /** Still held up, and will come. Never on the page of the doctor, and it says nothing about why. */
    | 'doctor_late'
    | 'patient'
    | 'consent'
    | 'adult'
    | 'start'
    | 'gate';

/** Why the page says it could not come in (`tried`). */
export type CallTriedReason =
    | 'no_microphone'
    | 'no_camera'
    | 'no_network'
    | 'no_browser'
    | 'other';

export type CallPage = {
    /** Why: what this call is. Who: all. Basis: routes. */
    consult: CallConsult;
    /** Why: which buttons. Who: all. Basis: D6. */
    role: CallRole;
    /** Why: whoever stands for the patient answers the bell and counts as "the patient is there". Who: all. Basis: D11. */
    isPatientSide: boolean;
    /** Why: who will be there (the doctor's face, name and number, five seconds or more before the call). Who: all. Basis: D8, plan-WP-12 D39. */
    doctor: CallDoctor;
    /** Why: whom the call is about. Who: all; age and sex for the doctor only. Basis: D8, plan-WP-19 D16. */
    patient: CallPatient;
    /** Why: how the page sends and how long it waits. Who: all. Basis: D13, D16. */
    media: CallMedia;
    /** Why: "under 5 minutes we ask you". Who: doctor; else null. Basis: D17. */
    enoughMinutes: number | null;
    /** Why: the live line, without the `private-` before it. Who: all. Basis: "Live channels". */
    channel: string;
    /** Why: every address of the page. Who: all. Basis: routes. */
    urls: CallUrls;
    /** Why: how it stands now; the same answer comes from `urls.state`. Who: all. Basis: D6 to D17. */
    state: CallState;
};

export type CallConsult = {
    /** Why: the name of the line. Who: all. Basis: routes. */
    id: string;
    /** Why: with a picture or sound alone. Who: all. Basis: D13. */
    mode: 'video' | 'audio';
    /** Why: "at 9 o'clock"; null as long as "a doctor now" has no doctor. Who: all. Basis: D4. */
    startsAt: string | null;
    /** Why: from when a place is given. Who: all. Basis: D4. */
    opensAt: string | null;
    /** Why: "a doctor now" has no fixed time to name. Who: all. Basis: plan-WP-12b. */
    isInstant: boolean;
};

export type CallDoctor = {
    /** Why: who it is; null before a doctor is found. Who: all. Basis: plan-WP-12 D39. */
    name: string | null;
    /** Why: "Dr." Who: all. Basis: plan-WP-12 D39. */
    title: string | null;
    /** Why: the face. Who: all. Basis: plan-WP-12 D39. */
    photoSmallUrl: string | null;
    /** Why: the number of the registration. Who: all. Basis: plan-WP-12 D39. */
    bmdcNumber: string | null;
};

export type CallPatient = {
    /** Why: whom the call is about. Who: all. Basis: D6. */
    name: string | null;
    /** Why: the doctor checks who it is. Who: doctor, after the consent to them; else null. Basis: D18, plan-WP-19 D16. */
    age: number | null;
    /** Why: the same. Who: doctor, after the consent to them; else null. Basis: D18, plan-WP-19 D16. */
    sex: 'female' | 'male' | 'other' | null;
};

export type CallMedia = {
    /** Why: lines of the picture we ask the camera for. Who: all. Basis: D13. */
    lines: number;
    /** Why: the most a picture may use. Who: all. Basis: D13. */
    kbps: number;
    /** Why: so long "connecting again" is said before the call counts as broken. Who: all. Basis: D16. */
    reconnectSeconds: number;
    /** Why: "the call is full". Who: all. Basis: D6. */
    maxPeople: number;
    /** Why: whoever saves data joins by sound and switches the camera on by hand. Who: all. Basis: FR-WEB-06. */
    startsWithPicture: boolean;
};

/** Every write is POST but `checklist` (PUT); null = not for this person. */
export type CallUrls = {
    /** POST `{take_over?: boolean}` to CallPlace. 409 too_early, no_doctor_yet, cannot_take_place, call_over, call_paused, other_device, room_full; 422 consent_required, adult_missing; 503 call_service_unavailable, practice_only. Who: all. Basis: D4. */
    token: string;
    /** GET to CallState. With the header `X-Dorodi-Poll: 1` it does not count as activity: send it while the page is NOT in the room, leave it out while it is. Who: all. Basis: D18. */
    state: string;
    /** POST `{reason: CallTriedReason}`, 204: "I wanted to come in and could not"; nobody pays for it. Who: all. Basis: D11. */
    tried: string;
    /** POST, 204: right after connecting and after each new track, so the server looks at once. Who: all. Basis: D9. */
    published: string;
    /** POST, 204: out at once. Who: all. Basis: D16. */
    leave: string;
    /** POST CallMinute, 204: once a minute. Who: all. Basis: D20. */
    numbers: string;
    /** GET `?after=<id>` to CallMessages, POST `{body}` to CallMessage. Who: all but a health worker. Basis: D19, WP-24 D23. */
    messages: string | null;
    /** GET to CallPapers, POST multipart `file` to CallPaper. Who: all but a health worker. Basis: D19, WP-24 D23. */
    papers: string | null;
    /** POST, 204: "I am coming". Who: whoever stands for the patient. Basis: D8. */
    ringAnswer: string | null;
    /** POST, 204: "not now". Who: whoever stands for the patient. Basis: D8. */
    ringDecline: string | null;
    /** GET to CallInvitations, POST `{phone}` to CallInvitations, DELETE `/{id}` to CallInvitations. Who: the patient and a manager. Basis: D6. */
    invitations: string | null;
    /** POST to CallDoctorAnswer: "Start". 409 consent_due, pass_offered. Who: doctor. Basis: D7. */
    start: string | null;
    /** POST to CallDoctorAnswer: rings again. Who: doctor. Basis: D8. */
    ring: string | null;
    /** POST to CallDoctorAnswer: always allowed. Who: doctor. Basis: D17, RT-24. */
    end: string | null;
    /** PUT `{key, state}` to CallDoctorAnswer. Who: doctor. Basis: D18. */
    checklist: string | null;
    /** POST `{is_enough, note?}` to CallDoctorAnswer with `isInTime`; the header `Idempotency-Key`. 409 already_decided, end_first; 422 note_missing. Who: doctor. Basis: D17. */
    enough: string | null;
    /** POST to CallDoctorAnswer: a new room. 409 consent_withdrawn, hold_over. Who: doctor. Basis: D17. */
    callAgain: string | null;
    /** POST `{step: 'agreed' | 'confirmed' | 'refused'}` to CallDoctorAnswer; the header `Idempotency-Key`. 409 no_consent_talk, consent_no_giver, consent_not_heard. Who: doctor. Basis: D24. */
    spokenConsent: string | null;
    /** POST to CallDoctorAnswer: begin although nothing is recorded. 409 recorder_not_ready. Who: doctor. Basis: D26. */
    withoutRecording: string | null;
    /** POST to CallDoctorAnswer: the consent is taken back, the call ends. 409 not_started. Who: whoever stands for the patient, and the doctor who heard it. Basis: D24. */
    takeConsentBack: string | null;
    /** The page where the doctor writes the prescription or closes without one. Who: doctor. Basis: plan-WP-17. */
    prescription: string | null;
    /** Where the page leads back to. Who: all. Basis: routes. */
    back: string;
};

/** Answer of `urls.token`: never kept, never logged. */
export type CallPlace = {
    /** Why: the address of the call server for the browser. Who: all. Basis: D3. */
    url: string;
    /** Why: opens this one place in this one room, for `calls.token_minutes`. Who: all. Basis: D5. */
    token: string;
    /** Why: which of `state.people` is me. Who: all. Basis: D3. */
    place: string;
    /** Why: a new one means a new room: connect again. Who: all. Basis: D17. */
    session: string;
};

/** Answer of `urls.state`, and `state` of the page and of every write of the doctor. */
export type CallState = {
    /** Why: the clock of the server. Who: all. Basis: D17. */
    now: string;
    /** Why: what the page shows. Who: all. Basis: "Every end". */
    status: CallStatus;
    /** Why: no place is given any more: show the end. Who: all. Basis: "Every end". */
    isOver: boolean;
    /** Why: the open room; null: none is open. Who: all. Basis: D4. */
    room: CallRoom | null;
    /** Why: "a doctor now" may get another doctor while the page is open; then the page asks for the new name. Who: all. Basis: plan-WP-12 D40. */
    doctorId: string | null;
    /** Why: one sentence about what is still missing; null: they can hear each other, or it is over. Who: all. Basis: D7. */
    waitsFor: CallWaitsFor | null;
    /** Why: everybody who is there, shown on every side. Who: all. Basis: D6. */
    people: CallPerson[];
    /** Why: my own place in the open room; null: I had none. Who: all. Basis: D6. */
    me: CallMe | null;
    /** Why: the bell. Who: all. Basis: D8. */
    ring: CallBell | null;
    /** Why: "the connection broke, we hold your time until". Who: all. Basis: D17. */
    held: CallHeld | null;
    /** Why: "this call is recorded", or why not; the word is `call.recording.<value>`; null: nothing to say. Who: all. Basis: D26. */
    recording: CallRecording | null;
    /** Why: the sign "AI is listening", only when the office has switched the sign on and it is true. Who: all. Basis: FR-CALL-12. */
    aiListens: boolean;
    /** Why: the talk in which the patient says yes by voice; null: there is none. Who: all. Basis: D24. */
    consentTalk: CallConsentTalk | null;
    /** Why: the bar of the doctor. Who: doctor; else null. Basis: D17, D18. */
    doctor: CallForDoctor | null;
};

/** What the server's own rows say about the recording. */
export type CallRecording =
    | 'practice'
    | 'off'
    | 'waits'
    | 'runs'
    | 'again'
    | 'without';

export type CallConsentTalk = {
    /** Why: `talk`: nothing is recorded; `recorded`: say it once more. Who: all. Basis: D24. */
    step: 'talk' | 'recorded';
    /** Why: the clock; at its end it is a no. Who: all. Basis: D24. */
    until: string | null;
};

export type CallRoom = {
    /** Why: differs from CallPlace.session: a new room was opened, ask for a new place. Who: all. Basis: D17. */
    id: string;
    /** Why: the doctor has pressed "Start". Who: all. Basis: D7. */
    startedAt: string | null;
    /** Why: since when the two hear each other: the clock of the call; null: nobody's media is shown or played. Who: all. Basis: D7. */
    hearsSince: string | null;
    /** Why: "the call ends at". Who: all. Basis: D17. */
    endsAt: string | null;
};

export type CallPerson = {
    /** Why: the name of the place in the room of LiveKit (`participant.identity`). Who: all. Basis: D3. */
    place: string;
    /** Why: "doctor", "family". Who: all. Basis: D6. */
    role: CallRole;
    /** Why: who is there. Who: all. Basis: D6. */
    name: string | null;
    /** Why: "you". Who: all. Basis: D6. */
    isMe: boolean;
};

export type CallMe = {
    /** Why: my place. Who: all. Basis: D3. */
    place: string;
    /** Why: the server sees me. Who: all. Basis: D9. */
    isIn: boolean;
    /** Why: `left`, `call_over`, `right_lost`, `other_doctor`; null: nobody took me out. Who: all. Basis: D6. */
    takenOut: string | null;
};

export type CallBell = {
    /** Why: one bell, one sound. Who: all. Basis: D8. */
    id: string;
    /** Why: it rings now. Who: all. Basis: D8. */
    isRinging: boolean;
    /** Why: when it falls silent. Who: all. Basis: D8. */
    endsAt: string | null;
    /** Why: "not now", for a minute. Who: all. Basis: D8. */
    declinedAt: string | null;
};

export type CallHeld = {
    /** Why: how long we hold the time. Who: all. Basis: D17. */
    until: string | null;
    /** Why: whom we wait for; null: nobody can say it, or the room is closed. Who: all. Basis: D17. */
    lost: 'doctor' | 'patient' | null;
};

export type CallForDoctor = {
    /** Why: no start while the patient was offered another doctor. Who: doctor. Basis: plan-WP-19. */
    passOffered: boolean;
    /** Why: no start without the consent. Who: doctor. Basis: D7. */
    consentDue: boolean;
    /** Why: "Start" leads to the talk in which the patient says yes. Who: doctor. Basis: D24. */
    byVoice: boolean;
    /** Why: the button "begin without a recording". Who: doctor. Basis: D26. */
    mayBeginWithout: boolean;
    /** Why: "End" now would ask "was it enough?". Who: doctor. Basis: D17. */
    endAsks: boolean;
    /** Why: `open`: the question stands; `late`: the time is over, the office decides, a word is still taken. Who: doctor. Basis: D17. */
    question: 'open' | 'late' | null;
    /** Why: the button. Who: doctor. Basis: D17. */
    canCallAgain: boolean;
    /** Why: after three the page advises to end. Who: doctor. Basis: D16. */
    callsWithoutAnswer: number;
    /** Why: the adult of a child has left; the doctor decides. Who: doctor. Basis: D6. */
    adultMissing: boolean;
    /** Why: how it ended. Who: doctor. Basis: D17. */
    outcome: 'enough' | 'not_enough' | null;
    /** Why: the points; the word is `call.checklist.<key>`. Who: doctor. Basis: D18. */
    checklist: CallPoint[];
};

export type CallPoint = {
    /** Why: names the point in the write. Who: doctor. Basis: D18. */
    key:
        | 'said_name_degree'
        | 'confirmed_age_identity'
        | 'adult_present_for_child';
    /** Why: ticked, does not apply, open. Who: doctor. Basis: D18. */
    state: 'open' | 'done' | 'not_applicable';
};

/** Answer of the writes of the doctor. */
export type CallDoctorAnswer = {
    /** Why: no second question is needed. Who: doctor. Basis: routes. */
    state: CallState;
    /** Why: only from `enough`: false = kept as a word, the office decides. Who: doctor. Basis: D17. */
    isInTime?: boolean;
};

// ---------------------------------------------------------------- Beside the call

/** Answer of GET `urls.messages`: oldest first, 50 at most; `?after=<id>` gives what came since. */
export type CallMessages = {
    /** Why: the lines. Who: all. Basis: D19. */
    messages: CallMessage[];
    /** Why: 30 minutes before the call until the consult is closed. Who: all. Basis: D19. */
    isOpen: boolean;
    /** Why: more stand after the last one: ask again with its id. Who: all. Basis: lists are paged. */
    hasMore: boolean;
    /** Why: another doctor has the patient since then and sees what was sent before. Who: all but the doctor; a guest only of a change since their own yes. Basis: D19, decision of 30 Dec. */
    takenOver: { name: string; at: string } | null;
};

/** Also the answer of POST `urls.messages`. */
export type CallMessage = {
    /** Why: names the line for `after`. Who: all. Basis: D19. */
    id: string;
    /** Why: what was written. Who: all. Basis: D19. */
    body: string;
    /** Why: who wrote it; null: they are gone. Who: all. Basis: D6. */
    name: string | null;
    /** Why: which side of the page. Who: all. Basis: D19. */
    isMe: boolean;
    /** Why: the doctor's lines look otherwise. Who: all. Basis: D6. */
    isDoctor: boolean;
    /** Why: when. Who: all. Basis: D19. */
    sentAt: string;
};

/** Answer of GET `urls.papers`: newest first, 50 at most. What the patient hid from this viewer is not in it. */
export type CallPapers = {
    /** Why: the papers of this consult. Who: all. Basis: D19. */
    papers: CallPaper[];
    /** Why: as for the messages. Who: all. Basis: D19. */
    isOpen: boolean;
};

/** Also the answer of POST `urls.papers`. */
export type CallPaper = {
    /** Why: one row. Who: all. Basis: D19. */
    id: string;
    /** Why: what it is called in the vault. Who: all. Basis: D19. */
    title: string;
    /** Why: who sent it. Who: all. Basis: D19. */
    name: string | null;
    /** Why: when. Who: all. Basis: D19. */
    sentAt: string;
    /** Why: a picture is shown. Always 'image' today: a PDF becomes pictures on its way into the vault. Who: all. Basis: D19. */
    kind: 'image' | 'pdf';
    /** Why: opens it, signed, for a few minutes; null: no longer shown, it was deleted from the record. Who: all. Basis: D19. */
    url: string | null;
};

/** Answer of every call of `urls.invitations`. It never says whether a number has an account. */
export type CallInvitations = {
    /** Why: who was asked. Who: the patient and a manager. Basis: D6. */
    invitations: CallInvitation[];
    /** Why: how long a code counts. Who: the patient and a manager. Basis: D6. */
    codeMinutes: number;
};

export type CallInvitation = {
    /** Why: takes it back. Who: the patient and a manager. Basis: D6. */
    id: string;
    /** Why: whom: the number with its middle hidden. Who: the patient and a manager. Basis: D6. */
    phone: string;
    /** Why: waits, is in, is too late. Who: the patient and a manager. Basis: D6. */
    state: 'waiting' | 'accepted' | 'expired';
    /** Why: until when the code counts. Who: the patient and a manager. Basis: D6. */
    expiresAt: string;
};

/** Body of POST `urls.numbers`: one minute of my own place. */
export type CallMinute = {
    /** The whole minute it is about, at most 3 back. */
    minute: string;
    kbps: number | null;
    /** Lost packets in a thousand. */
    lost: number | null;
    delay_ms: number | null;
    quality: 'excellent' | 'good' | 'poor' | 'lost' | null;
    video_on: boolean;
};

/** `/app/calls/code`: a guest types the code of the SMS and accepts the terms; then the page of the call opens. */
export type CallCodePage = {
    /** Why: the terms to tick; the bodies are the published text. Who: whoever is signed in. Basis: D6. */
    terms: CallTerms;
    /** POST form `{code, version, locale, agreed}`; errors under `code` and `agreed`. Who: whoever is signed in. Basis: D6. */
    postUrl: string;
};

export type CallTerms = {
    /** Why: which text was shown. Who: whoever is signed in. Basis: D6. */
    version: number;
    /** Why: heading. Who: whoever is signed in. Basis: D6. */
    title: string;
    /** Why: the text, markdown. Who: whoever is signed in. Basis: D6. */
    body: string;
    /** Why: in which language it was shown. Who: whoever is signed in. Basis: D6. */
    locale: 'bn' | 'en';
};

// ---------------------------------------------------------------- Component names

export type CallPageComponents = {
    'patient/calls/call': CallPage;
    'patient/calls/code': CallCodePage;
    'console/calls/call': CallPage;
};
