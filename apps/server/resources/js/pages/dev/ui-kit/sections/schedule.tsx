// Gallery section of the schedule parts (plan-WP-11, group D): the week, one block, the preview of a save, the list of
// days off, and the whole editor as DC-17 shows it.
import { ExceptionList } from '@/kit/schedule/exception-list';
import { ScheduleEditor } from '@/kit/schedule/schedule-editor';
import { SlotPreview } from '@/kit/schedule/slot-preview';
import { TimeBlock } from '@/kit/schedule/time-block';
import { WeekGrid } from '@/kit/schedule/week-grid';
import { KEPT, SCHEDULE_ACTIONS, fullPlan } from '@/kit/schedule/test-fixtures';

export default function ScheduleSection() {
    return (
        <div className="flex flex-col gap-8">
            <WeekGrid
                label="WeekGrid"
                empty="No shift"
                days={['Saturday', 'Sunday', 'Monday'].map((name, index) => ({
                    key: name,
                    name,
                    note: `${16 + index}/01/2027`,
                    blocks:
                        index === 1
                            ? [
                                  {
                                      key: 'a',
                                      content: (
                                          <TimeBlock
                                              times="8:00 am to 2:00 pm"
                                              details="Dr. Sample"
                                          />
                                      ),
                                  },
                              ]
                            : [],
                }))}
            />
            <SlotPreview
                answer={{ timesAdded: 14, timesRemoved: 6, keptConsults: KEPT }}
            />
            <ExceptionList exceptions={[]} onRemove={() => undefined} />
            <ScheduleEditor plan={fullPlan()} actions={SCHEDULE_ACTIONS} />
        </div>
    );
}
