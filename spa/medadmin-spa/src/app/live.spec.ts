import { describe, expect, it } from 'vitest';
import { parseBlock } from './core/live';

describe('SSE: разбор событий', () => {
  it('событие update с данными', () => {
    const m = parseBlock('event: update\ndata: {"topic":"study:5:1.2","data":{"pipeline":{"percent":40}}}');
    expect(m?.topic).toBe('study:5:1.2');
    expect(m?.data.pipeline.percent).toBe(40);
  });

  it('пинги, retry и чужие события пропускаются', () => {
    expect(parseBlock(': ping')).toBeNull();
    expect(parseBlock('retry: 3000')).toBeNull();
    expect(parseBlock('event: other\ndata: {}')).toBeNull();
  });

  it('битый JSON не роняет разбор', () => {
    expect(parseBlock('event: update\ndata: {oops')).toBeNull();
  });
});
