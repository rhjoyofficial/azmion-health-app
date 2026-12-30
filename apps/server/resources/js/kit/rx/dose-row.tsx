// The row of pictures of one medicine, as on the paper: drawing, words and number come from the server, so phone and paper say the same.
// A picture never stands alone; its words are there for everybody, so the drawing itself is hidden from a screen reader.
import type { RxCell, RxDrawing } from '@/types/prescriptions-patient';
import { cn } from '@/lib/utils';

export function DoseRow({ cells }: { cells: RxCell[] }) {
    return cells.length === 0 ? null : (
        <ul className="flex flex-wrap gap-2">
            {cells.map((cell, index) => (
                <li
                    key={index}
                    className="flex min-w-16 flex-col items-center gap-1 rounded-md border border-border-strong px-3 py-2 text-center text-text-primary"
                >
                    {cell.drawing === null ? null : (
                        <Drawing drawing={cell.drawing} />
                    )}
                    {cell.label === null ? null : (
                        <span className="text-label">{cell.label}</span>
                    )}
                    {cell.value === null ? null : (
                        <span className="text-body-strong">{cell.value}</span>
                    )}
                    {cell.boxes.length === 0 ? null : (
                        <span className="flex flex-wrap justify-center gap-1">
                            {cell.boxes.map((box, at) => (
                                <span
                                    key={at}
                                    className={cn(
                                        'rounded-sm border px-1.5 py-0.5 text-label',
                                        // The chosen days are filled and bold, so nobody needs a colour to tell them.
                                        box.on
                                            ? 'border-border-strong bg-surface-sunken font-bold'
                                            : 'border-border-default text-text-secondary line-through',
                                    )}
                                >
                                    {box.text}
                                </span>
                            ))}
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}

function Drawing({ drawing }: { drawing: RxDrawing }) {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 48 48"
            className="size-9"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.5"
            strokeLinecap="round"
            strokeLinejoin="round"
        >
            {drawing.circles.map((one, index) => (
                <circle key={index} cx={one.cx} cy={one.cy} r={one.r} />
            ))}
            {drawing.paths.map((one, index) => (
                <path key={index} d={one} />
            ))}
        </svg>
    );
}
