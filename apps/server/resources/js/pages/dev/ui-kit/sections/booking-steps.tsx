// Gallery section of the steps after a time was picked (plan-WP-12, group C): the clock of the held time, the form with the words of
// a booking that ran out, the recording, and the yes to the consult.
import { useState } from 'react';
import { ConsentSection } from '@/kit/booking/consent-section';
import { HoldClock } from '@/kit/booking/hold-clock';
import { IntakeSection } from '@/kit/booking/intake-section';
import {
    consentStep,
    intakeStep,
    voiceStep,
} from '@/kit/booking/test-fixtures';
import { VoiceRecorder } from '@/kit/booking/voice-recorder';

export default function BookingStepsSection() {
    const [serverNow] = useState(() => new Date());
    const payBy = new Date(serverNow.getTime() + 600_000).toISOString();

    return (
        <div className="flex max-w-2xl flex-col gap-8">
            <HoldClock payBy={payBy} serverNow={serverNow.toISOString()} />
            <IntakeSection
                step={{
                    ...intakeStep,
                    earlier: {
                        answers: [
                            { question: 'problem', answer: 'Sample words' },
                        ],
                        writtenAt: serverNow.toISOString(),
                    },
                }}
                readers={{ names: ['Sample Helper'], personName: 'Sample' }}
            />
            <VoiceRecorder step={voiceStep} />
            <ConsentSection step={consentStep} />
        </div>
    );
}
