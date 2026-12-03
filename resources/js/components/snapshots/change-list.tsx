import { Alert, AlertDescription } from '@/components/ui/alert';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { ChangeCounts } from '@/components/change-counts';
import type { Comparison, Titles } from '@/types/snapshots';

function TitleList({ heading, titles }: { heading: string; titles: Titles }) {
    if (titles.total === 0) {
        return null;
    }

    const hidden = titles.total - titles.shown.length;

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {heading} ({titles.total.toLocaleString('en')})
                </CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="flex flex-col gap-1 text-sm">
                    {titles.shown.map((entry) => (
                        <li key={entry.id}>{entry.title}</li>
                    ))}
                </ul>
                {hidden > 0 && (
                    <p className="mt-3 text-sm text-muted-foreground">
                        and {hidden.toLocaleString('en')} more that are not shown
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

export function ChangeList({ comparison }: { comparison: Comparison }) {
    if (comparison.error) {
        return (
            <Alert variant="destructive">
                <AlertDescription>{comparison.error}</AlertDescription>
            </Alert>
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <div className="flex items-center gap-3">
                <ChangeCounts changes={comparison.summary} />
                {comparison.identical && <span className="text-sm">The two lists are the same.</span>}
            </div>

            <TitleList heading="Added" titles={comparison.added} />
            <TitleList heading="Removed" titles={comparison.removed} />

            {comparison.updated.length > 0 && (
                <h2 className="text-sm font-medium">Modified ({comparison.updated.length.toLocaleString('en')})</h2>
            )}
            {comparison.updated.map((entry) => (
                <Card key={entry.id}>
                    <CardHeader>
                        <CardTitle>{entry.title}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Field</TableHead>
                                    <TableHead>Before</TableHead>
                                    <TableHead>After</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {entry.fields.map((field) => (
                                    <TableRow key={field.field}>
                                        <TableCell className="font-medium">{field.field}</TableCell>
                                        <TableCell className="max-w-xs whitespace-normal break-words text-destructive">
                                            {field.before}
                                        </TableCell>
                                        <TableCell className="max-w-xs whitespace-normal break-words text-success">
                                            {field.after}
                                            {field.delta && (
                                                <div className="mt-1 text-xs text-muted-foreground">{field.delta}</div>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}
