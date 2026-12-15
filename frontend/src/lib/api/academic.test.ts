import { afterEach, describe, expect, it, vi } from 'vitest';
import '../../test/setup';
import { apiClient } from './client';
import { academicApi } from './academic';

/** Imitate the Laravel paginator: `total` rows, sorted by name, served in pages. */
function mockPagedEndpoint(total: number, makeRow: (index: number) => Record<string, unknown>) {
  const rows = Array.from({ length: total }, (_, i) => makeRow(i));
  return vi.spyOn(apiClient, 'get').mockImplementation(async (_url, config) => {
    const params = (config?.params ?? {}) as { page?: number; per_page?: number };
    const perPage = params.per_page ?? 50;
    const page = params.page ?? 1;
    return {
      data: {
        success: true,
        message: 'ok',
        data: rows.slice((page - 1) * perPage, page * perPage),
        meta: { page, per_page: perPage, total, last_page: Math.max(1, Math.ceil(total / perPage)) },
      },
    } as never;
  });
}

afterEach(() => vi.restoreAllMocks());

describe('academicApi list loading', () => {
  it('returns every subject, not only the first page (subjects past the letter O)', async () => {
    // 230 subjects -> 3 pages of 100. Names run through the alphabet.
    const get = mockPagedEndpoint(230, (i) => ({
      id: `s-${i}`,
      name: `${String.fromCharCode(65 + Math.floor(i / 10))} subject ${i}`,
    }));

    const subjects = await academicApi.listSubjects({ is_active: true, education_system: 'secondary_general' });

    expect(subjects).toHaveLength(230);
    expect(new Set(subjects.map((s) => s.id)).size).toBe(230);
    expect(subjects.some((s) => s.name.startsWith('T'))).toBe(true);
    expect(get).toHaveBeenCalledTimes(3);
    // The caller's filters are kept on every page request.
    for (const call of get.mock.calls) {
      expect(call[0]).toBe('/subjects');
      expect(call[1]?.params).toMatchObject({ is_active: true, education_system: 'secondary_general', per_page: 100 });
    }
  });

  it('makes a single request when everything fits on one page', async () => {
    const get = mockPagedEndpoint(12, (i) => ({ id: `s-${i}`, name: `Subject ${i}` }));
    expect(await academicApi.listSubjects()).toHaveLength(12);
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('returns every class, not only the first 30', async () => {
    const get = mockPagedEndpoint(145, (i) => ({ id: `c-${i}`, name: `Class ${i}` }));
    const classes = await academicApi.listClasses({ academic_year_id: 'year-1' });
    expect(classes).toHaveLength(145);
    expect(get).toHaveBeenCalledTimes(2);
    expect(get.mock.calls[1][1]?.params).toMatchObject({ academic_year_id: 'year-1', page: 2 });
  });

  it('returns an empty list when there are no subjects', async () => {
    mockPagedEndpoint(0, (i) => ({ id: `s-${i}` }));
    expect(await academicApi.listSubjects()).toEqual([]);
  });
});
