// Gallery section of the pieces before a booking (plan-WP-12, group A): the line with 999, who to call
// and where to go, and the picker of a day and a time.
import { useState } from 'react';
import { DangerLine, Helplines, Hospitals } from '@/kit/booking/help-now';
import { SlotPicker } from '@/kit/booking/slot-picker';
import { useFormat } from '@/kit/i18n/hooks';
import type { FreeDay, PricedTime } from '@/types/booking-pages';

const days: FreeDay[] = [
    { day: '2027-01-15', free: 0 },
    { day: '2027-01-16', free: 2 },
    { day: '2027-01-17', free: 4 },
];
const times: PricedTime[] = ['10:00', '10:30'].map((time, index) => ({
    id: `time-${index}`,
    startsAt: `2027-01-16T${time}:00Z`,
    endsAt: `2027-01-16T${time}:00Z`,
    modes: ['video'],
    prices: { video: 500 + index * 100, audio: null },
}));

export default function BookingFindSection() {
    const format = useFormat();
    const [day, setDay] = useState('2027-01-16');
    const [slotId, setSlotId] = useState<string | null>('time-0');

    return (
        <div className="flex flex-col gap-8">
            <DangerLine emergencyUrl="#emergency" />
            <Helplines
                lines={[
                    {
                        id: 'line',
                        nameBn: 'স্বাস্থ্য বাতায়ন',
                        nameEn: 'Health line',
                        number: '16263',
                        available: null,
                    },
                ]}
            />
            <Hospitals
                place="Barguna Sadar"
                hospitals={[
                    {
                        id: 'hospital',
                        nameBn: 'বরগুনা জেনারেল হাসপাতাল',
                        nameEn: 'Barguna General Hospital',
                        kind: 'government',
                        phone: '01700000000',
                        address: null,
                        hasEmergency: true,
                        lat: '22.15',
                        lng: '90.11',
                    },
                ]}
            />
            <SlotPicker
                day={day}
                days={days}
                times={day === '2027-01-16' ? times : []}
                value={slotId}
                onDay={setDay}
                onPick={setSlotId}
                priceOf={(time) => format.money(time.prices.video ?? 0)}
            />
        </div>
    );
}
