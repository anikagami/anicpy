import { ListBrowser } from '@/components/lists/list-browser';
import type { ListProps } from '@/types/lists';

export default function Index(props: ListProps) {
    return <ListBrowser {...props} />;
}
