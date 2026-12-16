import React, { Fragment } from 'react';

/**
 * Minimal, safe Markdown renderer for AI responses.
 *
 * We deliberately avoid `dangerouslySetInnerHTML`: everything is rendered as
 * React text nodes, so a model (or a file it read) cannot inject HTML/JS into
 * the panel. Supported: fenced code, inline code, bold, italic, headings,
 * bullet/numbered lists, blockquotes and http(s) links.
 */
const inline = (text: string, keyPrefix: string): React.ReactNode[] => {
    const nodes: React.ReactNode[] = [];
    const pattern = /(`[^`\n]+`)|(\*\*[^*\n]+\*\*)|(\*[^*\n]+\*)|(https?:\/\/[^\s<>()]+)/g;
    let lastIndex = 0;
    let match: RegExpExecArray | null;
    let index = 0;

    while ((match = pattern.exec(text)) !== null) {
        if (match.index > lastIndex) {
            nodes.push(text.slice(lastIndex, match.index));
        }

        const token = match[0];
        const key = `${keyPrefix}-i${index++}`;

        if (token.startsWith('`')) {
            nodes.push(
                <code key={key} className={'rounded bg-black/40 px-1 py-0.5 font-mono text-[0.85em] text-venom-200'}>
                    {token.slice(1, -1)}
                </code>
            );
        } else if (token.startsWith('**')) {
            nodes.push(
                <strong key={key} className={'font-semibold text-neutral-50'}>
                    {inline(token.slice(2, -2), key)}
                </strong>
            );
        } else if (token.startsWith('*')) {
            nodes.push(
                <em key={key} className={'italic'}>
                    {inline(token.slice(1, -1), key)}
                </em>
            );
        } else {
            nodes.push(
                <a
                    key={key}
                    href={token}
                    target={'_blank'}
                    rel={'noopener noreferrer'}
                    className={'break-all text-venom-300 underline decoration-venom-500/40 hover:decoration-venom-400'}
                >
                    {token}
                </a>
            );
        }

        lastIndex = match.index + token.length;
    }

    if (lastIndex < text.length) {
        nodes.push(text.slice(lastIndex));
    }

    return nodes;
};

const renderBlock = (block: string, key: string): React.ReactNode => {
    const heading = /^(#{1,4})\s+(.*)$/.exec(block);
    if (heading) {
        return (
            <p key={key} className={'mt-3 mb-1 font-header text-sm font-semibold text-neutral-50 first:mt-0'}>
                {inline(heading[2], key)}
            </p>
        );
    }

    if (/^>\s?/.test(block)) {
        return (
            <blockquote
                key={key}
                className={'my-2 border-l-2 border-venom-500/40 bg-venom-500/5 px-3 py-1.5 text-neutral-400'}
            >
                {block
                    .split('\n')
                    .map((line) => line.replace(/^>\s?/, ''))
                    .join(' ')}
            </blockquote>
        );
    }

    const lines = block.split('\n');
    const isBullet = lines.every((line) => /^\s*[-*]\s+/.test(line));
    const isNumbered = lines.every((line) => /^\s*\d+[.)]\s+/.test(line));

    if (isBullet || isNumbered) {
        const items = lines.map((line, index) => (
            <li key={`${key}-l${index}`} className={'ml-4 list-outside'}>
                {inline(line.replace(/^\s*(?:[-*]|\d+[.)])\s+/, ''), `${key}-l${index}`)}
            </li>
        ));

        return (
            <ul key={key} className={'my-1.5 space-y-0.5 pl-4 ' + (isNumbered ? 'list-decimal' : 'list-disc')}>
                {items}
            </ul>
        );
    }

    return (
        <p key={key} className={'my-1.5 whitespace-pre-wrap break-words first:mt-0 last:mb-0'}>
            {inline(block, key)}
        </p>
    );
};

const Markdown = ({ content }: { content: string }) => {
    const parts = content.split(/```/);

    return (
        <div className={'text-sm leading-relaxed text-neutral-300'}>
            {parts.map((part, index) => {
                if (index % 2 === 1) {
                    const lines = part.replace(/^[a-zA-Z0-9_+-]*\n/, '').replace(/\n$/, '');

                    return (
                        <pre
                            key={`code-${index}`}
                            className={
                                'my-2 overflow-x-auto border border-white/10 bg-black/50 p-3 font-mono text-xs text-neutral-200'
                            }
                        >
                            <code>{lines}</code>
                        </pre>
                    );
                }

                const blocks = part.split(/\n{2,}/).filter((block) => block.trim() !== '');

                return (
                    <Fragment key={`text-${index}`}>
                        {blocks.map((block, blockIndex) => renderBlock(block.trim(), `b-${index}-${blockIndex}`))}
                    </Fragment>
                );
            })}
        </div>
    );
};

export default Markdown;
