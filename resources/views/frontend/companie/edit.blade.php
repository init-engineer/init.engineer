@extends('frontend.layouts.app')

@section('title', __('Companie Update - :name', ['name' => $companie->name]))
@section('meta_title', appName() . ' | ' . __('Companie Update - :name', ['name' => $companie->name]))
@section('meta_description', appName() . ' | ' . __('Companie Update - :name', ['name' => $companie->name]))

@section('content')
    <form method="post" class="container" style="min-width: 0" action="{{ route('frontend.companie.update', $companie->uuid) }}">
        @csrf
        @method('PATCH')
        {{-- 頂端公司名稱、相關連結 --}}
        <div class="row pb-2">
            <div class="col-12 col-md-8 media">
                <img src="{{ ($companie->getLogo() !== null) ? $companie->getLogo() : '/img/default/512x512.png' }}" class="mr-3 rounded" alt="Logo" style="width: 48px; height: 48px;">
                <div class="media-body">
                    <input type="text" name="name" aria-label="公司名稱" maxlength="191" class="form-control form-control-lg" placeholder="請輸入您的公司名稱，例如：ＯＯ股份有限公司" value="{{ old('name') ?? $companie->name }}" required />
                </div>
            </div>

            <div class="col-12 col-md-4">
                {{-- ... --}}
            </div>
        </div><!--row-->

        {{-- 橫幅、簡介、相關資訊 --}}
        <div class="row">
            <div class="col-12 col-md-8 media my-2">
                <img src="{{ ($companie->getBanner() !== null) ? $companie->getBanner() : '/img/default/1280x720.png' }}" class="w-100 rounded multi-form" alt="Banner">
            </div>

            <div class="col-12 col-md-4 my-2">
                <div class="card h-100">
                    <div class="card-body">
                        <textarea name="description" aria-label="公司簡介" maxlength="191" class="form-control card-text" style="font-size: 16px;" rows="3">{{ old('description', $companie->description) }}</textarea>
                        <hr>
                        <ul class="p-0" style="list-style: none;">
                            <li>
                                <select class="form-control mb-2" id="companie_area" name="area" aria-label="公司區域" required>
                                    <option selected disabled hidden>請選擇您公司所在的區域。</option>
                                    <option value="臺北市" {{ old('area', $companie->area) === '臺北市' ? 'selected' : '' }}>臺北市</option>
                                    <option value="新北市" {{ old('area', $companie->area) === '新北市' ? 'selected' : '' }}>新北市</option>
                                    <option value="桃園市" {{ old('area', $companie->area) === '桃園市' ? 'selected' : '' }}>桃園市</option>
                                    <option value="臺中市" {{ old('area', $companie->area) === '臺中市' ? 'selected' : '' }}>臺中市</option>
                                    <option value="臺南市" {{ old('area', $companie->area) === '臺南市' ? 'selected' : '' }}>臺南市</option>
                                    <option value="高雄市" {{ old('area', $companie->area) === '高雄市' ? 'selected' : '' }}>高雄市</option>
                                    <option value="基隆市" {{ old('area', $companie->area) === '基隆市' ? 'selected' : '' }}>基隆市</option>
                                    <option value="新竹市" {{ old('area', $companie->area) === '新竹市' ? 'selected' : '' }}>新竹市</option>
                                    <option value="嘉義市" {{ old('area', $companie->area) === '嘉義市' ? 'selected' : '' }}>嘉義市</option>
                                    <option value="新竹縣" {{ old('area', $companie->area) === '新竹縣' ? 'selected' : '' }}>新竹縣</option>
                                    <option value="苗栗縣" {{ old('area', $companie->area) === '苗栗縣' ? 'selected' : '' }}>苗栗縣</option>
                                    <option value="彰化縣" {{ old('area', $companie->area) === '彰化縣' ? 'selected' : '' }}>彰化縣</option>
                                    <option value="南投縣" {{ old('area', $companie->area) === '南投縣' ? 'selected' : '' }}>南投縣</option>
                                    <option value="雲林縣" {{ old('area', $companie->area) === '雲林縣' ? 'selected' : '' }}>雲林縣</option>
                                    <option value="嘉義縣" {{ old('area', $companie->area) === '嘉義縣' ? 'selected' : '' }}>嘉義縣</option>
                                    <option value="屏東縣" {{ old('area', $companie->area) === '屏東縣' ? 'selected' : '' }}>屏東縣</option>
                                    <option value="宜蘭縣" {{ old('area', $companie->area) === '宜蘭縣' ? 'selected' : '' }}>宜蘭縣</option>
                                    <option value="花蓮縣" {{ old('area', $companie->area) === '花蓮縣' ? 'selected' : '' }}>花蓮縣</option>
                                    <option value="臺東縣" {{ old('area', $companie->area) === '臺東縣' ? 'selected' : '' }}>臺東縣</option>
                                    <option value="澎湖縣" {{ old('area', $companie->area) === '澎湖縣' ? 'selected' : '' }}>澎湖縣</option>
                                    <option value="金門縣" {{ old('area', $companie->area) === '金門縣' ? 'selected' : '' }}>金門縣</option>
                                    <option value="連江縣" {{ old('area', $companie->area) === '連江縣' ? 'selected' : '' }}>連江縣</option>
                                    <option value="海外" {{ old('area', $companie->area) === '海外' ? 'selected' : '' }}>海外</option>
                                </select>
                            </li>
                            <li>
                                <div class="input-group input-group-sm mb-2">
                                    <input type="text" class="form-control" id="address" name="address" aria-label="地址" required value="{{ old('address', $companie->address) }}">
                                </div>
                            </li>
                            <li>
                                <div class="input-group input-group-sm mb-2">
                                    <div class="input-group-prepend">
                                        <span class="input-group-text">員工約</span>
                                    </div>
                                    <input type="text" class="form-control" id="scale" name="scale" value="{{ old('scale', $companie->scale) }}">
                                    <div class="input-group-append">
                                        <span class="input-group-text">人</span>
                                    </div>
                                </div>
                            </li>
                            <li>
                                <div class="input-group input-group-sm mb-2">
                                    <div class="input-group-prepend">
                                        <span class="input-group-text">資本額</span>
                                    </div>
                                    <input type="text" class="form-control" id="capital" name="capital" value="{{ old('capital', $companie->capital) }}">
                                    <div class="input-group-append">
                                        <span class="input-group-text">萬</span>
                                    </div>
                                </div>
                            </li>
                            <li>
                                <div class="input-group input-group-sm mb-2">
                                    <div class="input-group-prepend">
                                        <span class="input-group-text">統一編號</span>
                                    </div>
                                    <input type="text" class="form-control" id="tax" name="tax" value="{{ old('tax', $companie->tax) }}">
                                </div>
                            </li>
                            <li>
                                <label for="email">電子信箱</label>
                                <input type="email" class="form-control mb-2" id="email" name="email" required value="{{ old('email', $companie->email) }}">
                            </li>
                            <li>
                                <label for="phone">電話</label>
                                <input type="tel" class="form-control" id="phone" name="phone" value="{{ old('phone', $companie->phone) }}">
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div><!--row-->

        {{-- 中間內容 --}}
        <div class="row">
            {{-- 公司介紹 --}}
            <div class="col-12 col-md-9">
                @foreach($companie->content as $key => $value)
                    <div class="card my-4">
                        <div class="card-header">
                            <input type="text" name="sections[{{ $loop->index }}][title]" aria-label="區塊標題" class="form-control" value="{{ old('sections.'.$loop->index.'.title', $key) }}" required />
                        </div>
                        <div class="card-body">
                            <textarea name="sections[{{ $loop->index }}][body]" aria-label="區塊內容" class="form-control card-text" maxlength="2000" rows="3">{{ old('sections.'.$loop->index.'.body', $value) }}</textarea>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- 相關圖片 --}}
            <div class="col-12 col-md-3 pt-3">
                @foreach($companie->getPictures() as $picture)
                    <img class="gallery-slideshow w-100 p-2 multi-form" src="{{ $picture }}" />
                @endforeach
            </div>
        </div>
        <button type="submit" class="btn btn-dos my-3">儲存變更</button>
    </form>
@endsection
