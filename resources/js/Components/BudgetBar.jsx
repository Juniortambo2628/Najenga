import { formatCurrency } from '@/Config/currencies';

/** Spent as a share of the budget (0 when there's no budget), and whether it's over. */
export function budgetUse({ spent, budget }) {
    if (!budget) return { percent: 0, over: false };
    const percent = Math.round((spent / budget) * 100);
    return { percent, over: percent > 100 };
}

/**
 * Spending against a budget: "KES 1,200 of KES 5,000", the share, and a bar
 * that turns red when it's over. A project's (Overview) or a zone's.
 *
 * @param {number}  spent
 * @param {number}  [budget]   - none: "no budget set"
 * @param {string}  [currency]
 * @param {string}  label      - What it's the budget of, for the bar's name
 */
export default function BudgetBar({ spent, budget, currency, label }) {
    const { percent, over } = budgetUse({ spent, budget });
    return (
        <div>
            <div className="mb-1.5 flex items-baseline justify-between gap-2 text-xs">
                <span className="text-white/60">
                    {formatCurrency(spent, currency)} of {budget ? formatCurrency(budget, currency) : 'no budget set'}
                </span>
                {budget > 0 && <span className={over ? 'font-semibold text-rose-300' : 'text-white/50'}>{percent}%</span>}
            </div>
            <div
                role="progressbar"
                aria-label={`Budget used for ${label}`}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.min(percent, 100)}
                className="h-2 overflow-hidden rounded-full bg-white/10"
            >
                <div className={`h-full rounded-full ${over ? 'bg-rose-500' : 'bg-gradient-to-r from-[rgb(139,0,0)] to-[rgb(220,20,60)]'}`} style={{ width: `${Math.min(percent, 100)}%` }} />
            </div>
        </div>
    );
}
