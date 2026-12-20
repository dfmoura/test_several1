import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';
import {
  listViewRoot,
  rememberListView,
  rememberedListHref,
  resolveListHref,
} from '../src/lib/listView.ts';

const store = new Map<string, string>();

function installSession(): void {
  const sessionStorage = {
    getItem: (key: string) => store.get(key) ?? null,
    setItem: (key: string, value: string) => {
      store.set(key, value);
    },
    removeItem: (key: string) => {
      store.delete(key);
    },
    clear: () => {
      store.clear();
    },
    key: (index: number) => [...store.keys()][index] ?? null,
    get length() {
      return store.size;
    },
  };
  Object.defineProperty(globalThis, 'sessionStorage', {
    configurable: true,
    value: sessionStorage,
  });
}

describe('listView', () => {
  beforeEach(() => {
    store.clear();
    installSession();
  });

  afterEach(() => {
    store.clear();
  });

  it('só lembra o path canônico da lista', () => {
    assert.equal(listViewRoot('/orcamentos'), '/orcamentos');
    assert.equal(listViewRoot('/orcamentos/12'), null);
    assert.equal(listViewRoot('/compras/nfe-destinadas'), '/compras/nfe-destinadas');
  });

  it('reabre o último recorte da EMP quando o menu pede o path canônico', () => {
    rememberListView(7, '/orcamentos', '?status=CANCELADO&q=flexo');
    assert.equal(
      resolveListHref('/orcamentos', 7),
      '/orcamentos?status=CANCELADO&q=flexo',
    );
    assert.equal(resolveListHref('/orcamentos', 8), '/orcamentos');
  });

  it('query explícita no destino permanece (atalho cancelados / A1)', () => {
    rememberListView(7, '/orcamentos', '?q=antigo');
    assert.equal(
      resolveListHref('/orcamentos?status=CANCELADO', 7),
      '/orcamentos?status=CANCELADO',
    );
    rememberListView(7, '/empresas', '?emp=3&tab=contas');
    assert.equal(resolveListHref('/empresas?tab=a1', 7), '/empresas?tab=a1');
  });

  it('não grava detalhe nem href externo', () => {
    rememberListView(1, '/orcamentos/9', '?q=x');
    assert.equal(rememberedListHref(1, '/orcamentos'), null);
    rememberListView(1, '/orcamentos', '?q=ok');
    assert.equal(rememberedListHref(1, '/orcamentos'), '/orcamentos?q=ok');
  });
});
